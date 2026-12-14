<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Shift;
use App\Models\User;
use App\Support\Access;
use App\Support\Audit;
use App\Support\Period;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Koreksi presensi massal per cabang per tanggal (misal sistem error 26 Nov):
 * shift terpilih yang belum hadir dijadikan hadir sesuai jadwal, atau Alfa.
 */
class AttendanceBulkCorrectionService
{
    /**
     * Semua shift tersetujui di cabang pada tanggal itu, dengan presensi dan
     * percobaan absen terakhir yang ditolak (untuk melihat penyebabnya).
     *
     * @return Collection<int, array{shift: Shift, attendance: ?Attendance, rejected: ?object, correctable: bool}>
     */
    public function rows(int $branchId, string $date): Collection
    {
        $shifts = Shift::with(['user', 'attendance'])
            ->where('branch_id', $branchId)->where('status', 'approved')->whereNotNull('user_id')
            ->whereDate('start_at', $date)->orderBy('start_at')->get();

        $attempts = DB::table('attendance_attempts')
            ->whereIn('shift_id', $shifts->pluck('id')->all() ?: [-1])
            ->where('result', 'rejected')->orderByDesc('id')->get()
            ->groupBy('shift_id');

        return $shifts->map(fn (Shift $shift) => [
            'shift' => $shift,
            'attendance' => $shift->attendance,
            'rejected' => $attempts->get($shift->id)?->first(),
            'correctable' => ! $shift->attendance || in_array($shift->attendance->status, ['absent', 'rejected'], true),
        ]);
    }

    /**
     * @param  array<int>  $shiftIds
     * @return int Jumlah shift yang dikoreksi
     */
    public function apply(int $branchId, string $date, array $shiftIds, string $mode, string $reason, User $actor): int
    {
        abort_unless(Access::canReviewAttendance() && Access::branch($branchId), 403);
        abort_unless(in_array($mode, ['present', 'absent'], true), 422);
        Period::writable($branchId, $date);

        $rows = $this->rows($branchId, $date)->filter(fn ($r) => $r['correctable'] && in_array($r['shift']->id, $shiftIds, true));
        abort_if($rows->isEmpty(), 422, 'Tidak ada shift yang bisa dikoreksi pada pilihan ini.');

        $count = 0;
        DB::transaction(function () use ($rows, $mode, $reason, $actor, &$count) {
            foreach ($rows as $row) {
                $shift = $row['shift'];
                if ($shift->user_id === $actor->id && ! Access::admin()) {
                    continue; // manajer tidak mengoreksi presensinya sendiri
                }
                $flag = ['bulk_correction' => true, 'by' => $actor->id, 'by_name' => $actor->name, 'reason' => $reason, 'recorded_at' => now('Asia/Jakarta')->toDateTimeString()];
                $values = $mode === 'present'
                    ? ['status' => 'corrected', 'checkin_at' => Carbon::parse($shift->start_at), 'checkout_at' => Carbon::parse($shift->end_at)]
                    : ['status' => 'absent', 'checkin_at' => null, 'checkout_at' => null];
                $values += ['late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 0, 'overtime_approved_by' => null];

                $attendance = $row['attendance'];
                if ($attendance) {
                    $before = $attendance->toArray();
                    $attendance->update($values + ['flags' => array_merge($attendance->flags ?? [], [$flag])]);
                } else {
                    $before = null;
                    $attendance = Attendance::create($values + ['shift_id' => $shift->id, 'user_id' => $shift->user_id, 'flags' => [$flag]]);
                }
                Audit::record('attendance', $attendance->id, 'bulk_correction', $reason, $before, $values);
                $count++;
            }
        });

        return $count;
    }
}
