<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class Period
{
    public static function writable(int $branchId, string $date): void
    {
        $day = substr($date, 0, 10);
        // Cek periode menurut cut-off dan bulan kalender (periode lama sebelum cut-off berlaku).
        $months = array_unique([PayrollPeriod::monthFor($day), substr($day, 0, 7)]);
        $runs = DB::table('payroll_runs')->where('branch_id', $branchId)
            ->whereIn('month', $months)->whereIn('status', ['approved', 'locked'])->get();

        foreach ($runs as $run) {
            $range = PayrollPeriod::stored($run);
            $closed = $day >= $range['start']->toDateString() && $day <= $range['end']->toDateString();
            abort_if($closed, 409, 'Periode payroll sudah disetujui atau dikunci.');
        }
    }

    /**
     * Shift backup lintas cabang dibayar di payroll cabang asal karyawan, jadi
     * periode cabang shift maupun cabang karyawan harus sama-sama masih terbuka.
     */
    public static function writableShift(object $shift): void
    {
        $day = $shift->start_at instanceof \DateTimeInterface ? $shift->start_at->format('Y-m-d') : substr((string) $shift->start_at, 0, 10);
        self::writable((int) $shift->branch_id, $day);
        $homeBranch = DB::table('users')->where('id', $shift->user_id)->value('branch_id');
        if ($homeBranch && (int) $homeBranch !== (int) $shift->branch_id) {
            self::writable((int) $homeBranch, $day);
        }
    }
}
