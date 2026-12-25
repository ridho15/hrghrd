<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceException;
use App\Models\LeaveRequest;
use App\Models\PayrollAdjustment;
use App\Models\PayrollExclusion;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\Shift;
use App\Models\User;
use App\Support\AdjustmentCategory;
use App\Support\Audit;
use App\Support\PayrollPeriod;
use Illuminate\Support\Facades\DB;

class PayrollService
{
    public function blockers(int $branchId, string $month): array
    {
        $range = PayrollPeriod::range($month, $branchId);
        $first = $range['start']->toDateString();
        $last = $range['end']->toDateString();
        $blockers = [];
        // Shift cabang ini ditambah shift backup karyawan cabang ini di cabang lain:
        // keduanya dibayar di payroll cabang ini.
        $ofBranch = function ($q) use ($branchId) {
            $q->where(function ($w) use ($branchId) {
                $w->where('branch_id', $branchId)
                    ->orWhereIn('user_id', User::where('branch_id', $branchId)->select('id'));
            });
        };

        if (Shift::where($ofBranch)->where('start_at', '>=', $first)
            ->where('start_at', '<=', $last . ' 23:59:59')->where('status', 'draft')->exists()) {
            $blockers[] = 'Shift draf';
        }

        if (Shift::where($ofBranch)->where('start_at', '>=', $first)
            ->where('start_at', '<=', $last . ' 23:59:59')->where('end_at', '>', now('Asia/Jakarta'))->exists()) {
            $blockers[] = 'Shift belum selesai';
        }

        if (Attendance::whereHas('shift', function ($q) use ($ofBranch, $first, $last) {
            $q->where($ofBranch)->where('start_at', '>=', $first)->where('start_at', '<=', $last . ' 23:59:59');
        })->whereNotNull('checkin_at')->whereNull('checkout_at')->exists()) {
            $blockers[] = 'Absensi belum check-out';
        }

        if (Attendance::whereHas('shift', function ($q) use ($ofBranch, $first, $last) {
            $q->where($ofBranch)->where('start_at', '>=', $first)->where('start_at', '<=', $last . ' 23:59:59');
        })->where('overtime_minutes', '>', 0)->whereNull('overtime_approved_by')->exists()) {
            $blockers[] = 'Lembur belum diputuskan';
        }

        if (DB::table('overtime_entries')->join('users', 'users.id', '=', 'overtime_entries.user_id')
            ->where('users.branch_id', $branchId)->where('overtime_entries.status', 'pending')
            ->whereBetween('overtime_entries.date', [$first, $last])->exists()) {
            $blockers[] = 'Input lembur belum diputuskan';
        }

        if (LeaveRequest::whereHas('user', function ($q) use ($branchId) {
            $q->where('branch_id', $branchId);
        })->where('start_date', '<=', $last)->where('end_date', '>=', $first)->where('status', 'pending')->exists()) {
            $blockers[] = 'Pengajuan tertunda';
        }

        if (AttendanceException::whereHas('shift', function ($q) use ($ofBranch, $first, $last) {
            $q->where($ofBranch)->where('start_at', '>=', $first)->where('start_at', '<=', $last . ' 23:59:59');
        })->where('status', 'pending')->exists()) {
            $blockers[] = 'Pengecualian absensi tertunda';
        }

        return $blockers;
    }

    public function generate(int $branchId, string $month, PayrollCalculator $calculator): PayrollRun
    {
        $run = PayrollRun::where('branch_id', $branchId)->where('month', $month)->first();
        abort_if($run && $run->status !== 'draft', 409, 'Periode sudah disetujui atau dikunci.');

        return DB::transaction(function () use ($branchId, $month, $calculator, $run) {
            $payrollRun = $run ?: PayrollRun::create([
                'branch_id' => $branchId,
                'month' => $month,
                'status' => 'draft',
            ]);

            $range = PayrollPeriod::range($month, $branchId);
            $payrollRun->update([
                'period_start' => $range['start']->toDateString(),
                'period_end' => $range['end']->toDateString(),
            ]);
            $employees = $this->employeesFor($branchId, $month);

            $payrollRun->lines()->delete();

            foreach ($employees as $employee) {
                $detail = $calculator->calculate($employee, $month);
                PayrollLine::create([
                    'payroll_run_id' => $payrollRun->id,
                    'user_id' => $employee->id,
                    'breakdown' => $detail,
                    'net' => $detail['net'],
                ]);
            }

            Audit::record('payroll_run', $payrollRun->id, 'generate', null, null, ['employee_count' => $employees->count()]);

            return $payrollRun;
        });
    }

    public function approve(int $branchId, string $month, PayrollCalculator $calculator, User $approver): PayrollRun
    {
        $run = PayrollRun::where('branch_id', $branchId)->where('month', $month)->first();
        abort_unless($run && $run->status === 'draft', 409, 'Buat draf dulu.');
        $range = PayrollPeriod::range($month, $branchId);
        abort_if(now('Asia/Jakarta')->lte($range['end']->copy()->endOfDay()), 409, 'Periode payroll belum berakhir.');

        $blockers = $this->blockers($branchId, $month);
        abort_if(! empty($blockers), 409, 'Selesaikan shift, pengajuan, dan pengecualian yang tertunda sebelum persetujuan.');

        $saved = $run->lines()->get()->keyBy('user_id');
        $employees = $this->employeesFor($branchId, $month);

        abort_if($saved->count() !== $employees->count(), 409, 'Draf payroll berubah. Buat ulang dan periksa kembali.');

        foreach ($employees as $employee) {
            $expected = json_decode(json_encode($calculator->calculate($employee, $month)), true);
            $actual = $saved->get($employee->id)?->breakdown;
            if (is_string($actual)) {
                $actual = json_decode($actual, true);
            }
            abort_if($actual != $expected, 409, 'Draf payroll berubah. Buat ulang dan periksa kembali.');
            abort_if(($expected['net'] ?? 0) < 0, 409, "Gaji bersih {$employee->name} minus. Kurangi kasbon/potongan dulu sebelum menyetujui payroll.");
        }

        $run->update([
            'period_start' => $range['start']->toDateString(),
            'period_end' => $range['end']->toDateString(),
            'status' => 'approved',
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ]);

        Audit::record('payroll_run', $run->id, 'approve');

        return $run;
    }

    public function lock(int $branchId, string $month, User $locker): PayrollRun
    {
        $run = PayrollRun::where('branch_id', $branchId)->where('month', $month)->first();
        abort_unless($run && $run->status === 'approved', 409, 'Setujui payroll dulu.');

        $last = PayrollPeriod::range($month, $branchId)['end']->copy()->endOfDay();
        abort_if(now('Asia/Jakarta')->lte($last), 409, 'Periode payroll belum berakhir.');
        abort_if(! empty($this->blockers($branchId, $month)), 409, 'Masih ada pekerjaan tertunda.');

        $run->update([
            'status' => 'locked',
            'locked_by' => $locker->id,
            'locked_at' => now(),
        ]);

        Audit::record('payroll_run', $run->id, 'lock');

        return $run;
    }

    /**
     * Karyawan cabang yang bekerja setidaknya satu hari dalam periode payroll.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, User>
     */
    public function employeesFor(int $branchId, string $month): \Illuminate\Database\Eloquent\Collection
    {
        return $this->employeesQuery($branchId, $month)->get();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<User>
     */
    public function employeesQuery(int $branchId, string $month): \Illuminate\Database\Eloquent\Builder
    {
        $range = PayrollPeriod::range($month, $branchId);

        // Akun nonaktif tanpa tanggal berhenti dan akun/cabang uji tidak ikut payroll.
        return User::where('branch_id', $branchId)
            ->whereIn('role', ['employee', 'manager'])
            ->where('is_test', false)
            ->whereHas('branch', fn ($q) => $q->where('is_test', false))
            ->where(fn ($q) => $q->where('active', true)->orWhereNotNull('ended_at'))
            ->where('hired_at', '<=', $range['end']->toDateString())
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $range['start']->toDateString()))
            // Pindah cabang setelah payroll disetujui: yang sudah masuk payroll final cabang
            // lain untuk periode ini tidak dibayar lagi di cabang baru.
            ->whereNotIn('id', DB::table('payroll_lines')
                ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_lines.payroll_run_id')
                ->where('payroll_runs.month', $month)
                ->where('payroll_runs.branch_id', '!=', $branchId)
                ->whereIn('payroll_runs.status', ['approved', 'locked'])
                ->select('payroll_lines.user_id'));
    }

    /**
     * Karyawan cabang yang tidak ikut payroll beserta alasannya, untuk ditampilkan
     * sebagai pengingat (bukan pengunci).
     *
     * @return array<int, string>
     */
    public function excludedNotes(int $branchId): array
    {
        $notes = [];
        $inactive = User::where('branch_id', $branchId)->whereIn('role', ['employee', 'manager'])
            ->where('active', false)->whereNull('ended_at')->orderBy('name')->pluck('name');
        foreach ($inactive as $name) {
            $notes[] = "{$name} (nonaktif tanpa tanggal berhenti: isi tanggal berhenti bila masih perlu prorata)";
        }
        $test = User::where('branch_id', $branchId)->where('is_test', true)->orderBy('name')->pluck('name');
        foreach ($test as $name) {
            $notes[] = "{$name} (akun uji)";
        }

        return $notes;
    }

    public function markPaidOutside(array $data, User $creator): PayrollExclusion
    {
        $employee = User::findOrFail($data['user_id']);
        abort_if(PayrollRun::where('branch_id', $employee->branch_id)->where('month', $data['month'])
            ->where('status', '!=', 'draft')->exists(), 409, 'Periode telah disetujui.');

        $exclusion = PayrollExclusion::updateOrCreate(
            ['user_id' => $employee->id, 'month' => $data['month']],
            ['reason' => $data['reason'], 'amount_paid' => $data['amount_paid'] ?? null, 'created_by' => $creator->id],
        );
        Audit::record('payroll_exclusion', $exclusion->id, 'paid_outside', $data['reason'], null, $exclusion->toArray());

        return $exclusion;
    }

    public function unmarkPaidOutside(int $userId, string $month): void
    {
        $employee = User::findOrFail($userId);
        abort_if(PayrollRun::where('branch_id', $employee->branch_id)->where('month', $month)
            ->where('status', '!=', 'draft')->exists(), 409, 'Periode telah disetujui.');
        $exclusion = PayrollExclusion::where('user_id', $userId)->where('month', $month)->firstOrFail();
        Audit::record('payroll_exclusion', $exclusion->id, 'undo_paid_outside', null, $exclusion->toArray());
        $exclusion->delete();
    }

    public function addAdjustment(array $data, User $creator): PayrollAdjustment
    {
        $employee = User::findOrFail($data['user_id']);
        abort_if(PayrollRun::where('branch_id', $employee->branch_id)->where('month', $data['month'])
            ->where('status', '!=', 'draft')->exists(), 409, 'Periode telah disetujui.');

        $category = $data['category'] ?? null;
        $adjustment = PayrollAdjustment::create([
            'user_id' => $data['user_id'],
            'month' => $data['month'],
            'amount' => $category ? AdjustmentCategory::signed($category, (int) $data['amount']) : $data['amount'],
            'category' => $category,
            'branch_id' => $category === 'backup' ? ($data['branch_id'] ?? null) : null,
            'event_date' => $data['event_date'] ?? null,
            'reason' => $data['reason'],
            'created_by' => $creator->id,
        ]);

        Audit::record('payroll_adjustment', $adjustment->id, 'create', $data['reason'], null, ['amount' => $data['amount']]);

        return $adjustment;
    }
}
