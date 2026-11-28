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
        $unpaidDates = array_values(array_unique(array_merge($deductibleUnpaidLeave,$missing)));
        $unpaidDates = array_values(array_filter($unpaidDates, fn ($d) => $d >= $employedStart->toDateString() && $d <= $employedEnd->toDateString()));

        $lateSources = []; $overtimeSources = [];
        $totalWeightedHours = 0.0;
        $totalOvertimeUnits = 0;
        $totalOvertimePay = 0;

        // Lembur per hari yang diinput dan disetujui (overtime_entries).
        $overtimeEntries = DB::table('overtime_entries')
            ->where('user_id', $employee->id)->where('status', 'approved')
            ->whereBetween('date', [$first->toDateString(), $last->toDateString()])
            ->orderBy('start_at')->get();
        $entryDates = $overtimeEntries->map(fn ($e) => substr((string) $e->date, 0, 10))->unique()->all();
        $positionId = isset($employee->position_id) ? (int) $employee->position_id : null;
        // Batas harian berlaku per HARI (jumlah semua input lembur di tanggal itu), bukan per input.
        $usedPerDay = [];
        foreach ($overtimeEntries as $entry) {
            $policy = OvertimePolicy::for($entry->branch_id ? (int) $entry->branch_id : ($employee->branch_id ?? null), $positionId);
            $day = substr((string) $entry->date, 0, 10);
            $used = $usedPerDay[$day] ?? 0;
            $allowed = $policy['max_daily_minutes'] > 0 ? max(0, $policy['max_daily_minutes'] - $used) : PHP_INT_MAX;
            $minutes = min((int) $entry->minutes, $allowed);
            $usedPerDay[$day] = $used + $minutes;
            $calc = OvertimePolicy::pay($minutes, (float) $employee->base_salary, $policy);
            $overtimeSources[] = [
                'overtime_entry_id' => $entry->id,
                'date'          => substr((string) $entry->date, 0, 10),
                'minutes'       => $minutes,
                'units'         => $calc['units'],
                'pay'           => $calc['pay'],
                'description'   => $calc['description'] . ' - ' . $entry->reason,
            ];
            $totalOvertimeUnits += $calc['units'];
            $totalOvertimePay += $calc['pay'];
            $totalWeightedHours += $calc['weighted_hours'];
        }

        $shiftById = $shifts->keyBy('id');
        foreach ($attendances as $attendance) {
            if (! in_array($attendance->status, ['absent', 'early_checkout', 'rejected'], true) && $attendance->late_units > 0) {
                $lateSources[] = ['attendance_id'=>$attendance->id,'units'=>$attendance->late_units];
            }
            $shift = $shiftById->get($attendance->shift_id);
            $shiftDate = $shift ? substr($shift->start_at, 0, 10) : null;
            // Hari yang sudah punya input lembur tidak dihitung lagi dari jam pulang.
            if ($shiftDate !== null && in_array($shiftDate, $entryDates, true)) {
                continue;
            }
            $policy = OvertimePolicy::for($shift?->branch_id ? (int) $shift->branch_id : ($employee->branch_id ?? null), $positionId);
            $cappedOvertime = OvertimePolicy::cap((int) $attendance->overtime_minutes, $policy['max_daily_minutes']);
            if ($attendance->overtime_approved_by && $cappedOvertime > 0) {
                $calc = OvertimePolicy::pay($cappedOvertime, (float) $employee->base_salary, $policy);
                $overtimeSources[] = [
                    'attendance_id' => $attendance->id,
                    'date'          => $shiftDate,
                    'minutes'       => $cappedOvertime,
                    'units'         => $calc['units'],
                    'pay'           => $calc['pay'],
                    'description'   => $calc['description'],
                ];
                $totalOvertimeUnits += $calc['units'];
                $totalOvertimePay += $calc['pay'];
                $totalWeightedHours += $calc['weighted_hours'];
            }
        }
        $lateUnits = array_sum(array_column($lateSources,'units'));
        $overtimeMinutes = array_sum(array_column($overtimeSources,'minutes'));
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
            'overtime_scheme'=>Rules::get('overtime_rate_scheme'),
            'overtime_basis'=>Rules::get('overtime_calculation_basis'),
            'overtime_unit_minutes'=>Rules::int('overtime_unit_minutes'),
            'overtime_rate_per_unit'=>Rules::int('overtime_rate_per_unit'),
            'adjustments'=>$adjustments, 'manual_total'=>$manual,
            'bonus_total'=>$bonusTotal, 'kasbon_total'=>$kasbonTotal,
            'adjustments_by_category'=>$allowanceByCategory,
            'total_shifts'=>$shifts->count(), 'present_shifts'=>$attendances->where('status', 'present')->count(),
            'late_penalty_enabled'=>$latePenaltyEnabled,
            'training'=>$training,
            'net'=>$base-$unpaid-$late+$overtime+$manual,
        ];

        // Sudah dibayar di luar sistem: rincian tetap terlihat, nominal tidak dihitung lagi.
        $outside = DB::table('payroll_exclusions')->where('user_id', $employee->id)->where('month', $month)->first();
        if ($outside) {
            $breakdown['paid_outside'] = ['reason' => $outside->reason, 'amount_paid' => $outside->amount_paid !== null ? (int) $outside->amount_paid : null];
            foreach (['prorated_base', 'unpaid_deduction', 'late_deduction', 'overtime_pay', 'manual_total', 'bonus_total', 'kasbon_total', 'net'] as $key) {
                $breakdown[$key] = 0;
            }
        }

        return $breakdown;
    }
}
