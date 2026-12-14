<?php

namespace App\Services;

use App\Support\PayrollPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Rekap presensi per cabang per periode payroll, format seperti rekap manual admin:
 * kode harian dan jumlah H (masuk), T (training), A (alfa), I (izin), S (sakit),
 * C (cuti), L (libur), jumlah telat, jam lembur, dan keterangan.
 *
 * Aturan kode per hari (urutan):
 * 1. Izin/cuti/sakit yang disetujui: S (dengan surat) / A (sakit tanpa surat, dihitung Alfa),
 *    I (izin), C (cuti tahunan, ganti cuti, cuti tidak dibayar), L (hari libur/day off).
 * 2. Ada shift tersetujui dan presensi hadir/telat/terkoreksi: H, atau T bila status training.
 * 3. Shift tersetujui sudah lewat tanpa presensi, Alfa, ditolak, atau pulang awal: A
 *    (sama dengan dasar potongan payroll).
 * 4. Tidak ada shift: L. Tanggal yang belum lewat: kosong.
 */
class AttendanceRecapService
{
    public const CODES = ['H', 'T', 'A', 'I', 'S', 'C', 'L'];

    /**
     * @return array{range: array{start: Carbon, end: Carbon}, dates: array<int, string>, rows: array<int, array<string, mixed>>, backups: array<int, array<string, mixed>>}
     */
    public function build(int $branchId, string $month): array
    {
        $range = PayrollPeriod::range($month, $branchId);
        $dates = [];
        for ($d = $range['start']->copy(); $d->lte($range['end']); $d->addDay()) {
            $dates[] = $d->toDateString();
        }
        $today = now('Asia/Jakarta')->toDateString();

        $employees = app(PayrollService::class)->employeesQuery($branchId, $month)->with('position')->orderBy('name')->get();
        $ids = $employees->pluck('id')->all() ?: [-1];
        $from = $dates[0];
        $to = end($dates);

        $shifts = DB::table('shifts')->whereIn('user_id', $ids)->where('status', 'approved')
            ->whereBetween('start_at', [$from . ' 00:00:00', $to . ' 23:59:59'])->get();
        $attendances = DB::table('attendances')->whereIn('shift_id', $shifts->pluck('id')->all() ?: [-1])->get()->keyBy('shift_id');
        $leaves = DB::table('leave_days as d')->join('leave_requests as r', 'r.id', '=', 'd.leave_request_id')
            ->whereIn('r.user_id', $ids)->where('d.status', 'approved')->whereBetween('d.date', [$from, $to])
            ->get(['r.user_id', 'd.date', 'd.paid', 'r.type', 'r.certificate_path']);
        $overtime = DB::table('overtime_entries')->whereIn('user_id', $ids)->where('status', 'approved')
            ->whereBetween('date', [$from, $to])->get(['user_id', 'date', 'minutes']);

        $shiftsByUserDate = [];
        foreach ($shifts as $s) {
            $shiftsByUserDate[$s->user_id][substr($s->start_at, 0, 10)][] = $s;
        }
        $leaveByUserDate = [];
        foreach ($leaves as $l) {
            $leaveByUserDate[$l->user_id][substr((string) $l->date, 0, 10)] = $l;
        }
        $overtimeByUser = [];
        $overtimeDates = [];
        foreach ($overtime as $o) {
            $overtimeByUser[$o->user_id] = ($overtimeByUser[$o->user_id] ?? 0) + (int) $o->minutes;
            $overtimeDates[$o->user_id][substr((string) $o->date, 0, 10)] = true;
        }

        $rows = [];
        foreach ($employees as $emp) {
            $isTraining = ($emp->employment_status ?? null) === 'training';
            $counts = array_fill_keys(self::CODES, 0);
            $days = [];
            $notes = [];
            $lateCount = 0;
            $checkoutOvertime = 0;

            foreach ($dates as $date) {
                $code = '';
                $leave = $leaveByUserDate[$emp->id][$date] ?? null;
                $dayShifts = $shiftsByUserDate[$emp->id][$date] ?? [];

                if ($leave) {
                    [$code, $note] = match ($leave->type) {
                        // Sakit dihitung S bila ada surat atau dibayar (misal hasil revisi); selain itu Alfa.
                        'sick' => ($leave->certificate_path || $leave->paid) ? ['S', null] : ['A', 'sakit tanpa surat'],
                        'izin' => ['I', null],
                        'day_off' => ['L', null],
                        default => ['C', $leave->type === 'unpaid_leave' ? 'cuti tidak dibayar' : null],
                    };
                    if ($note) {
                        $notes[] = $this->short($date) . ' ' . $note;
                    }
                } elseif ($dayShifts) {
                    $present = false;
                    $past = false;
                    foreach ($dayShifts as $s) {
                        $att = $attendances->get($s->id);
                        if ($att && in_array($att->status, ['present', 'late', 'corrected'], true)) {
                            $present = true;
                            if ((int) $att->late_units > 0) {
                                $lateCount++;
                            }
                            // Sama seperti payroll: hari dengan input lembur tidak dihitung lagi dari jam pulang.
                            if (! isset($overtimeDates[$emp->id][$date])) {
                                $checkoutOvertime += $att->overtime_approved_by ? (int) $att->overtime_minutes : 0;
                            }
                        } elseif ($att && $att->status === 'early_checkout') {
                            $notes[] = $this->short($date) . ' pulang awal';
                        }
                        if (Carbon::parse($s->end_at, 'Asia/Jakarta')->isPast()) {
                            $past = true;
                        }
                    }
                    $code = $present ? ($isTraining ? 'T' : 'H') : ($past ? 'A' : '');
                } elseif ($date <= $today) {
                    $code = 'L';
                }

                if ($code !== '') {
                    $counts[$code]++;
                }
                $days[$date] = $code;
            }

            $alfaDates = array_keys(array_filter($days, fn ($c) => $c === 'A'));
            if ($alfaDates) {
                array_unshift($notes, 'Alfa ' . implode(', ', array_map(fn ($d) => $this->short($d), $alfaDates)));
            }

            $rows[] = [
                'employee' => $emp,
                'days' => $days,
                'counts' => $counts,
                'present_total' => $counts['H'] + $counts['T'],
                'late_count' => $lateCount,
                'overtime_hours' => round((($overtimeByUser[$emp->id] ?? 0) + $checkoutOvertime) / 60, 1),
                'notes' => implode('; ', array_unique($notes)),
            ];
        }

        return ['range' => $range, 'dates' => $dates, 'rows' => $rows, 'backups' => $this->backups($branchId, $month)];
    }

    /**
     * Karyawan cabang lain yang membackup cabang ini dalam periode: hari masuk di
     * cabang ini, jam lembur di cabang ini, dan tunjangan backup ke cabang ini.
     * Biaya tetap dibayar lewat payroll cabang asal; di sini tercatat untuk cabang tujuan.
     *
     * @return array<int, array{name: string, home_branch: string, days: int, overtime_hours: float, allowance: int}>
     */
    public function backups(int $branchId, string $month): array
    {
        $range = PayrollPeriod::range($month, $branchId);
        $from = $range['start']->toDateString();
        $to = $range['end']->toDateString();

        $out = [];
        $add = function (int $userId) use (&$out) {
            $out[$userId] ??= ['days' => 0, 'overtime_minutes' => 0, 'allowance' => 0];
        };

        $shifts = DB::table('shifts')->join('users', 'users.id', '=', 'shifts.user_id')
            ->join('attendances', 'attendances.shift_id', '=', 'shifts.id')
            ->where('shifts.branch_id', $branchId)->where('users.branch_id', '!=', $branchId)
            ->whereIn('attendances.status', ['present', 'late', 'corrected'])
            ->whereBetween('shifts.start_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->select('shifts.user_id')->get();
        foreach ($shifts as $s) {
            $add((int) $s->user_id);
            $out[$s->user_id]['days']++;
        }

        $ot = DB::table('overtime_entries')->join('users', 'users.id', '=', 'overtime_entries.user_id')
            ->where('overtime_entries.branch_id', $branchId)->where('users.branch_id', '!=', $branchId)
            ->where('overtime_entries.status', 'approved')->whereBetween('overtime_entries.date', [$from, $to])
            ->select('overtime_entries.user_id', 'overtime_entries.minutes')->get();
        foreach ($ot as $o) {
            $add((int) $o->user_id);
            $out[$o->user_id]['overtime_minutes'] += (int) $o->minutes;
        }

        $adj = DB::table('payroll_adjustments')->where('branch_id', $branchId)->where('category', 'backup')
            ->where('month', $month)->select('user_id', 'amount')->get();
        foreach ($adj as $a) {
            $add((int) $a->user_id);
            $out[$a->user_id]['allowance'] += (int) $a->amount;
        }

        if ($out === []) {
            return [];
        }
        $users = DB::table('users')->leftJoin('branches', 'branches.id', '=', 'users.branch_id')
            ->whereIn('users.id', array_keys($out))->get(['users.id', 'users.name', 'branches.name as branch_name'])->keyBy('id');

        $rows = [];
        foreach ($out as $userId => $v) {
            $u = $users->get($userId);
            $rows[] = [
                'name' => $u->name ?? 'Karyawan',
                'home_branch' => $u->branch_name ?? '-',
                'days' => $v['days'],
                'overtime_hours' => round($v['overtime_minutes'] / 60, 1),
                'allowance' => $v['allowance'],
            ];
        }
        usort($rows, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * Baris untuk berkas Excel (baris pertama = judul kolom).
     *
     * @param  array{dates: array<int, string>, rows: array<int, array<string, mixed>>}  $recap
     * @return array<int, array<int, string|int|float|null>>
     */
    public function sheet(array $recap): array
    {
        $header = ['No', 'Nama', 'Jabatan'];
        foreach ($recap['dates'] as $date) {
            $header[] = (string) (int) substr($date, 8, 2);
        }
        array_push($header, 'Hari Masuk', 'A', 'I', 'S', 'C', 'L', 'Training', 'Telat (kali)', 'Lembur (jam)', 'Keterangan');

        $out = [$header];
        foreach ($recap['rows'] as $i => $row) {
            $line = [$i + 1, $row['employee']->name, $row['employee']->position?->name ?? ''];
            foreach ($recap['dates'] as $date) {
                $line[] = $row['days'][$date] ?? '';
            }
            $c = $row['counts'];
            array_push($line, $row['present_total'], $c['A'], $c['I'], $c['S'], $c['C'], $c['L'], $c['T'], $row['late_count'], $row['overtime_hours'], $row['notes']);
            $out[] = $line;
        }

        if (! empty($recap['backups'])) {
            $out[] = [];
            $out[] = ['Backup dari cabang lain', 'Cabang asal', 'Hari masuk di cabang ini', 'Lembur (jam)', 'Tunjangan backup (Rp)'];
            foreach ($recap['backups'] as $b) {
                $out[] = [$b['name'], $b['home_branch'], $b['days'], $b['overtime_hours'], $b['allowance']];
            }
        }

        return $out;
    }

    private function short(string $date): string
    {
        return substr($date, 8, 2) . '/' . substr($date, 5, 2);
    }
}
