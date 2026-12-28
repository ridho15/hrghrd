<?php

namespace App\Services;

use App\Support\OvertimePolicy;
use App\Support\PayrollPeriod;
use App\Support\Rules;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class PayrollCalculator
{
    public function calculate(object $employee, string $month): array
    {
        // Periode payroll mengikuti tanggal cut-off (default 21 s.d. 20 bulan berikutnya).
        $nominal = PayrollPeriod::nominal($month);
        $range = PayrollPeriod::range($month, isset($employee->branch_id) ? (int) $employee->branch_id : null);
        $first = $range['start']->copy();
        $last = $range['end']->copy();
        // Tarif harian memakai panjang periode nominal agar periode transisi yang lebih
        // pendek tidak membuat potongan per hari membengkak.
        $days = (int) $nominal['start']->diffInDays($nominal['end']) + 1;
        $periodDays = (int) $first->diffInDays($last) + 1;
        $hired = $employee->hired_at ? Carbon::parse($employee->hired_at, 'Asia/Jakarta')->startOfDay() : $first;
        $employedStart = $hired->greaterThan($first) ? $hired : $first;
        $ended = $employee->ended_at ? Carbon::parse($employee->ended_at, 'Asia/Jakarta')->startOfDay() : $last->copy();
        $employedEnd = $ended->lessThan($last) ? $ended : $last->copy();
        $employedDays = $employedStart->greaterThan($employedEnd) ? 0 : (int)$employedStart->diffInDays($employedEnd) + 1;
        $dailyDivisor = Rules::get('daily_divisor') === 'fixed_30' ? 30 : $days;
        $daily = (float) $employee->base_salary / $dailyDivisor;

        // PP 35/2021 statutory hourly rate: 1/173 of monthly salary
        $divisor = Rules::int('hourly_divisor');
        $hourly = ($employee->base_salary > 0)
            ? (($divisor === 24 || $divisor === 173)
                ? ((float) $employee->base_salary / 173)
                : ((float) $employee->base_salary / max(1, $divisor)))
            : 0.0;

        $leaveDays = DB::table('leave_days as d')->join('leave_requests as r','r.id','=','d.leave_request_id')
            ->where('r.user_id',$employee->id)->where('d.status','approved')
            ->whereBetween('d.date',[$first->toDateString(),$last->toDateString()])
            ->select('d.date','d.paid','r.id as request_id')->get();
        $paidLeave = $leaveDays->where('paid',1)->pluck('date')->all();
        $unpaidLeaveDates = $leaveDays->where('paid',0)->pluck('date')->unique()->values()->all();

        $shifts = DB::table('shifts')->where('user_id',$employee->id)->where('status','approved')
            ->whereBetween('start_at',[$first->toDateTimeString(),$last->copy()->endOfDay()->toDateTimeString()])->get();
        $shiftIds = $shifts->pluck('id')->all();
        $shiftDates = $shifts->map(fn ($s) => substr($s->start_at, 0, 10))->unique()->all();

        // Only penalize unpaid leave on scheduled work days (or weekdays if not rostered)
        $deductibleUnpaidLeave = array_values(array_filter($unpaidLeaveDates, function ($d) use ($shiftDates, $shifts) {
            if ($shifts->isNotEmpty()) {
                return in_array($d, $shiftDates, true);
            }
            return ! Carbon::parse($d, 'Asia/Jakarta')->isWeekend();
        }));

        $attendances = DB::table('attendances')->whereIn('shift_id',$shiftIds ?: [-1])->get()->keyBy('shift_id');
        $missing = [];
        foreach ($shifts as $shift) {
            $date = substr($shift->start_at,0,10);
            if (in_array($date,$paidLeave,true) || in_array($date,$deductibleUnpaidLeave,true)) continue;
            if (Carbon::parse($shift->end_at,'Asia/Jakarta')->isPast() &&
                (!$attendances->get($shift->id) || in_array($attendances->get($shift->id)->status, ['absent', 'early_checkout', 'rejected'], true))) {
                $missing[] = $date;
            }
        }
        // Karyawan jam kantor: shift dibuat saat ia membuka aplikasi. Hari kerja yang sudah
        // lewat tanpa shift sama sekali (tidak pernah absen) tidak boleh hilang diam-diam.
        // Tidak dipotong otomatis karena hari libur nasional belum tercatat di sistem;
        // ditampilkan supaya admin mengecek lalu mengoreksi lewat Koreksi Massal.
        $officeNoRecordDates = [];
        if (($employee->schedule_type ?? 'shift') === 'office_hours') {
            $workDays = explode(',', (string) (Rules::get('office_work_days') ?: '1,2,3,4,5'));
            $leaveDates = $leaveDays->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
            $today = Carbon::now('Asia/Jakarta')->startOfDay();
            for ($d = $employedStart->copy(); $d->lessThanOrEqualTo($employedEnd) && $d->lessThan($today); $d->addDay()) {
                $ds = $d->toDateString();
                if (in_array((string) $d->dayOfWeekIso, $workDays, true)
                    && ! in_array($ds, $shiftDates, true) && ! in_array($ds, $leaveDates, true)) {
                    $officeNoRecordDates[] = $ds;
                }
            }
        }
        $unpaidDates = array_values(array_unique(array_merge($deductibleUnpaidLeave,$missing)));
        $unpaidDates = array_values(array_filter($unpaidDates, fn ($d) => $d >= $employedStart->toDateString() && $d <= $employedEnd->toDateString()));

        $lateSources = []; $overtimeSources = [];
        $totalWeightedHours = 0.0;
        $totalOvertimeUnits = 0;
        $totalOvertimePay = 0;

        $shiftById = $shifts->keyBy('id');
        foreach ($attendances as $attendance) {
            if (! in_array($attendance->status, ['absent', 'early_checkout', 'rejected'], true) && $attendance->late_units > 0) {
                $lateSources[] = ['attendance_id' => $attendance->id, 'units' => $attendance->late_units];
            }
        }

        // Lembur per hari yang diinput (overtime_entries) & lembur check-out (attendances),
        // diproses kronologis agar deposit sisa menit mengalir lintas hari dan lintas bulan.
        $positionId = isset($employee->position_id) ? (int) $employee->position_id : null;
        $depositMin = max(0, Rules::int('overtime_deposit_min_minutes'));
        $roundingMode = Rules::get('overtime_rounding_mode');
        $globalScheme = Rules::get('overtime_rate_scheme');
        $globalUnitMinutes = max(1, Rules::int('overtime_unit_minutes'));

        $depositIn = $depositMin > 0 && $roundingMode === 'floor'
            ? $this->priorOvertimeDeposit($employee, $first, $positionId, $depositMin, $globalScheme, $globalUnitMinutes)
            : 0;
        $depositBalance = $depositIn;

        $events = $this->collectOvertimeEvents($employee, $first, $last, $shifts, $attendances, $positionId);
        $actualOvertimeMinutes = 0;
        foreach ($events as $ev) {
            $minutes = $ev['minutes'];
            $actualOvertimeMinutes += $minutes;
            $policy = $ev['policy'];
            $unitMinutes = $policy['rate_per_hour'] !== null ? 60 : $globalUnitMinutes;
            $usesDeposit = $depositMin > 0 && $roundingMode === 'floor'
                && ($policy['rate_per_hour'] !== null || $globalScheme !== 'statutory_pp35');

            $payableMinutes = $usesDeposit
                ? $this->applyOvertimeDeposit($minutes, $unitMinutes, $depositMin, $depositBalance)
                : $minutes;

            $calc = OvertimePolicy::pay($payableMinutes, (float) $employee->base_salary, $policy);
            $source = [
                'date' => $ev['date'],
                'minutes' => $minutes,
                'payable_minutes' => $payableMinutes,
                'units' => $calc['units'],
                'pay' => $calc['pay'],
                'description' => $ev['description_suffix'] !== null
                    ? $calc['description'] . ' - ' . $ev['description_suffix']
                    : $calc['description'],
            ];
            if ($ev['overtime_entry_id'] !== null) {
                $source['overtime_entry_id'] = $ev['overtime_entry_id'];
            }
            if ($ev['attendance_id'] !== null) {
                $source['attendance_id'] = $ev['attendance_id'];
            }
            $overtimeSources[] = $source;
            $totalOvertimeUnits += $calc['units'];
            $totalOvertimePay += $calc['pay'];
            $totalWeightedHours += $calc['weighted_hours'];
        }
        $lateUnits = array_sum(array_column($lateSources,'units'));
        $overtimeMinutes = $actualOvertimeMinutes;
        $adjustments = DB::table('payroll_adjustments')
            ->where('user_id', $employee->id)
            ->where('month', $month)
            ->get(['id', 'amount', 'reason', 'category', 'branch_id', 'event_date'])
            ->map(fn ($item) => (array) $item)
            ->toArray();
        // Rekap per kategori (transport, backup, insentif, bonus, kasbon, lainnya).
        $allowanceByCategory = [];
        foreach ($adjustments as $adj) {
            $key = $adj['category'] ?? ((int) $adj['amount'] < 0 ? 'kasbon' : 'bonus');
            $allowanceByCategory[$key] = ($allowanceByCategory[$key] ?? 0) + (int) $adj['amount'];
        }
        $manual = array_sum(array_column($adjustments, 'amount'));
        // Dihitung per baris penyesuaian (bukan dari netto manual_total), supaya
        // bonus dan kasbon di bulan yang sama tidak saling menutupi di slip gaji
        // — netto saja tidak cukup untuk merekonstruksi dua kategori terpisah.
        $bonusTotal = array_sum(array_filter(array_column($adjustments, 'amount'), fn ($a) => $a > 0));
        $kasbonTotal = abs(array_sum(array_filter(array_column($adjustments, 'amount'), fn ($a) => $a < 0)));
        // Kasbon yang dicatat HR di menu Kasbon: dipotong penuh di periode tanggal kasbon.
        $cashAdvances = DB::table('cash_advances')
            ->where('user_id', $employee->id)->where('month', $month)->where('status', 'active')
            ->orderBy('given_at')->orderBy('id')
            ->get(['id', 'given_at', 'amount', 'reason'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'given_at' => substr((string) $c->given_at, 0, 10), 'amount' => (int) $c->amount, 'reason' => $c->reason])
            ->all();
        $cashAdvanceTotal = (int) array_sum(array_column($cashAdvances, 'amount'));
        $kasbonTotal += $cashAdvanceTotal;
        $base = ($employedDays >= $periodDays) ? (int) $employee->base_salary : (int) round($daily * $employedDays);
        $unpaid = (int) round($daily * count($unpaidDates));
        // Denda telat bisa dimatikan per cabang (rekap manual sebagian cabang tidak menghitung telat).
        $latePenaltyEnabled = ! isset($employee->branch_id)
            || (bool) (DB::table('branches')->where('id', $employee->branch_id)->value('late_penalty_enabled') ?? true);
        $late = $latePenaltyEnabled ? $lateUnits * Rules::int('late_penalty_per_unit') : 0;

        // Karyawan training: uang training flat menggantikan gaji pokok, tanpa potongan alfa/telat.
        $training = null;
        if (($employee->employment_status ?? null) === 'training') {
            $allowance = (int) ($employee->training_allowance ?? Rules::int('training_allowance_default'));
            // Hari masuk = tanggal berbeda dengan presensi hadir (pulang awal tidak dihitung, sama seperti potongan payroll).
            $presentShiftIds = $attendances->whereIn('status', ['present', 'late', 'corrected'])->pluck('shift_id')->all();
            $presentDays = $shifts->whereIn('id', $presentShiftIds)->map(fn ($s) => substr($s->start_at, 0, 10))->unique()->count();
            $perDay = Rules::get('training_allowance_basis') === 'per_day';
            // Flat per periode tetap diprorata bila masuk/keluar di tengah periode.
            $base = $perDay ? $allowance * $presentDays
                : (($employedDays >= $periodDays) ? $allowance : (int) round($allowance * $employedDays / max(1, $days)));
            $unpaid = 0;
            $late = 0;
            $training = ['allowance' => $allowance, 'basis' => $perDay ? 'per_day' : 'per_period', 'present_days' => $presentDays];
        }
        $overtime = $totalOvertimePay;

        $breakdown = [
            'monthly_salary'=>(int)$employee->base_salary,
            'period_start'=>$first->toDateString(), 'period_end'=>$last->toDateString(), 'period_days'=>$periodDays,
            'calendar_days'=>$days, 'daily_divisor'=>$dailyDivisor,
            'employed_days'=>$employedDays, 'daily_rate'=>round($daily,2), 'hourly_rate'=>round($hourly,2),
            'prorated_base'=>$base, 'unpaid_dates'=>$unpaidDates, 'unpaid_deduction'=>$unpaid,
            'late_units'=>$lateUnits, 'late_sources'=>$lateSources, 'late_deduction'=>$late,
            'overtime_minutes'=>$overtimeMinutes, 'overtime_sources'=>$overtimeSources,
            'overtime_units'=>$totalOvertimeUnits, 'overtime_pay'=>$overtime,
            'overtime_deposit_in'=>$depositIn, 'overtime_deposit_out'=>$depositBalance,
            'overtime_deposit_min_minutes'=>$depositMin,
            'overtime_scheme'=>$globalScheme,
            'overtime_basis'=>Rules::get('overtime_calculation_basis'),
            'overtime_unit_minutes'=>Rules::int('overtime_unit_minutes'),
            'overtime_rate_per_unit'=>Rules::int('overtime_rate_per_unit'),
            'adjustments'=>$adjustments, 'manual_total'=>$manual,
            'bonus_total'=>$bonusTotal, 'kasbon_total'=>$kasbonTotal,
            'cash_advances'=>$cashAdvances, 'cash_advance_total'=>$cashAdvanceTotal,
            'adjustments_by_category'=>$allowanceByCategory,
            'total_shifts'=>$shifts->count(), 'present_shifts'=>$attendances->where('status', 'present')->count(),
            'late_penalty_enabled'=>$latePenaltyEnabled,
            'office_no_record_dates'=>$officeNoRecordDates,
            'training'=>$training,
            // Gaji sebelum kasbon (yang dihasilkan karyawan) dan sisa yang ditransfer.
            'gross_before_advance'=>$base-$unpaid-$late+$overtime+$manual,
            'net'=>$base-$unpaid-$late+$overtime+$manual-$cashAdvanceTotal,
        ];

        // Sudah dibayar di luar sistem: rincian tetap terlihat, nominal tidak dihitung lagi.
        $outside = DB::table('payroll_exclusions')->where('user_id', $employee->id)->where('month', $month)->first();
        if ($outside) {
            $breakdown['paid_outside'] = ['reason' => $outside->reason, 'amount_paid' => $outside->amount_paid !== null ? (int) $outside->amount_paid : null];
            foreach (['prorated_base', 'unpaid_deduction', 'late_deduction', 'overtime_pay', 'manual_total', 'bonus_total', 'kasbon_total', 'cash_advance_total', 'gross_before_advance', 'net'] as $key) {
                $breakdown[$key] = 0;
            }
        }

        return $breakdown;
    }

    /**
     * Kumpulkan kejadian lembur yang disetujui dalam rentang periode secara kronologis,
     * sekaligus mengekstrak sumber keterlambatan dari absensi.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $shifts
     * @param  \Illuminate\Support\Collection<int, object>  $attendances
     * @return array<int, array<string, mixed>>
     */
    private function collectOvertimeEvents(
        object $employee,
        Carbon $first,
        Carbon $last,
        $shifts,
        $attendances,
        ?int $positionId,
    ): array {
        $overtimeEntries = DB::table('overtime_entries')
            ->where('user_id', $employee->id)->where('status', 'approved')
            ->whereBetween('date', [$first->toDateString(), $last->toDateString()])
            ->orderBy('date')->orderBy('start_at')->orderBy('id')->get();
        $entryDates = $overtimeEntries->map(fn ($e) => substr((string) $e->date, 0, 10))->unique()->all();

        $events = [];
        $usedPerDay = [];
        foreach ($overtimeEntries as $entry) {
            $policy = OvertimePolicy::for($entry->branch_id ? (int) $entry->branch_id : ($employee->branch_id ?? null), $positionId);
            $day = substr((string) $entry->date, 0, 10);
            $used = $usedPerDay[$day] ?? 0;
            $allowed = $policy['max_daily_minutes'] > 0 ? max(0, $policy['max_daily_minutes'] - $used) : PHP_INT_MAX;
            $minutes = min((int) $entry->minutes, $allowed);
            $usedPerDay[$day] = $used + $minutes;
            $events[] = [
                'sort_key' => $day . ' ' . substr((string) $entry->start_at, 11, 8) . '#' . str_pad((string) $entry->id, 8, '0', STR_PAD_LEFT),
                'date' => $day,
                'minutes' => $minutes,
                'policy' => $policy,
                'overtime_entry_id' => $entry->id,
                'attendance_id' => null,
                'description_suffix' => $entry->reason,
            ];
        }

        $shiftById = $shifts->keyBy('id');
        foreach ($attendances as $attendance) {
            $shift = $shiftById->get($attendance->shift_id);
            $shiftDate = $shift ? substr($shift->start_at, 0, 10) : null;
            if ($shiftDate !== null && in_array($shiftDate, $entryDates, true)) {
                continue;
            }
            $policy = OvertimePolicy::for($shift?->branch_id ? (int) $shift->branch_id : ($employee->branch_id ?? null), $positionId);
            $cappedOvertime = OvertimePolicy::cap((int) $attendance->overtime_minutes, $policy['max_daily_minutes']);
            if ($attendance->overtime_approved_by && $cappedOvertime > 0) {
                $events[] = [
                    'sort_key' => ($shiftDate ?? '0000-00-00') . ' ' . ($shift ? substr($shift->start_at, 11, 8) : '00:00:00') . '#' . str_pad((string) $attendance->id, 8, '0', STR_PAD_LEFT),
                    'date' => $shiftDate,
                    'minutes' => $cappedOvertime,
                    'policy' => $policy,
                    'overtime_entry_id' => null,
                    'attendance_id' => $attendance->id,
                    'description_suffix' => null,
                ];
            }
        }

        usort($events, static fn (array $a, array $b): int => strcmp($a['sort_key'], $b['sort_key']));

        return $events;
    }

    /**
     * Hitung saldo deposit sisa menit lembur dari periode sebelum `$first`
     * secara kronologis agar tidak hangus saat tutup buku payroll sebelumnya.
     */
    private function priorOvertimeDeposit(
        object $employee,
        Carbon $first,
        ?int $positionId,
        int $depositMin,
        string $globalScheme,
        int $globalUnitMinutes,
    ): int {
        $beforeDate = $first->toDateString();
        $beforeDateTime = $first->copy()->startOfDay()->toDateTimeString();

        $priorEntries = DB::table('overtime_entries')
            ->where('user_id', $employee->id)
            ->where('status', 'approved')
            ->where('date', '<', $beforeDate)
            ->orderBy('date')->orderBy('start_at')->orderBy('id')
            ->get();

        $entryDates = $priorEntries->map(fn ($e) => substr((string) $e->date, 0, 10))->unique()->all();

        $priorAttendances = DB::table('attendances as a')
            ->join('shifts as s', 's.id', '=', 'a.shift_id')
            ->where('s.user_id', $employee->id)
            ->where('s.status', 'approved')
            ->where('s.start_at', '<', $beforeDateTime)
            ->whereNotNull('a.overtime_approved_by')
            ->where('a.overtime_minutes', '>', 0)
            ->select('a.id', 'a.overtime_minutes', 's.branch_id', 's.start_at')
            ->orderBy('s.start_at')
            ->get();

        $events = [];
        $usedPerDay = [];
        foreach ($priorEntries as $entry) {
            $policy = OvertimePolicy::for($entry->branch_id ? (int) $entry->branch_id : ($employee->branch_id ?? null), $positionId);
            $day = substr((string) $entry->date, 0, 10);
            $used = $usedPerDay[$day] ?? 0;
            $allowed = $policy['max_daily_minutes'] > 0 ? max(0, $policy['max_daily_minutes'] - $used) : PHP_INT_MAX;
            $minutes = min((int) $entry->minutes, $allowed);
            $usedPerDay[$day] = $used + $minutes;
            $events[] = [
                'sort_key' => $day . ' ' . substr((string) $entry->start_at, 11, 8) . '#' . str_pad((string) $entry->id, 8, '0', STR_PAD_LEFT),
                'minutes' => $minutes,
                'policy' => $policy,
            ];
        }

        foreach ($priorAttendances as $att) {
            $shiftDate = substr((string) $att->start_at, 0, 10);
            if (in_array($shiftDate, $entryDates, true)) {
                continue;
            }
            $policy = OvertimePolicy::for($att->branch_id ? (int) $att->branch_id : ($employee->branch_id ?? null), $positionId);
            $capped = OvertimePolicy::cap((int) $att->overtime_minutes, $policy['max_daily_minutes']);
            if ($capped > 0) {
                $events[] = [
                    'sort_key' => $shiftDate . ' ' . substr((string) $att->start_at, 11, 8) . '#' . str_pad((string) $att->id, 8, '0', STR_PAD_LEFT),
                    'minutes' => $capped,
                    'policy' => $policy,
                ];
            }
        }

        usort($events, static fn (array $a, array $b): int => strcmp($a['sort_key'], $b['sort_key']));

        $depositBalance = 0;
        foreach ($events as $ev) {
            $policy = $ev['policy'];
            $unitMinutes = $policy['rate_per_hour'] !== null ? 60 : $globalUnitMinutes;
            $usesDeposit = $policy['rate_per_hour'] !== null || $globalScheme !== 'statutory_pp35';
            if ($usesDeposit) {
                $this->applyOvertimeDeposit($ev['minutes'], $unitMinutes, $depositMin, $depositBalance);
            }
        }

        return $depositBalance;
    }

    private function applyOvertimeDeposit(int $minutes, int $unitMinutes, int $depositMin, int &$depositBalance): int
    {
        $wholeMinutes = intdiv($minutes, $unitMinutes) * $unitMinutes;
        $remainder = $minutes % $unitMinutes;
        if ($remainder >= $depositMin) {
            $depositBalance += $remainder;
        }
        $bonusUnits = intdiv($depositBalance, $unitMinutes);
        $depositBalance %= $unitMinutes;

        return $wholeMinutes + ($bonusUnits * $unitMinutes);
    }
}
