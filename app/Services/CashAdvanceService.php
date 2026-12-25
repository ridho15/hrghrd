<?php

namespace App\Services;

use App\Models\CashAdvance;
use App\Models\PayrollRun;
use App\Models\User;
use App\Support\Access;
use App\Support\Audit;
use App\Support\PayrollPeriod;
use App\Support\Rules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kasbon dicatat oleh HR/Super Admin dan dipotong penuh dari gaji periode
 * payroll (cut-off 21-20) tempat tanggal kasbon jatuh.
 */
final class CashAdvanceService
{
    /** Hanya Super Admin/HR yang boleh mencatat atau membatalkan kasbon. */
    public static function canRecord(): bool
    {
        return Access::hr();
    }

    /** Batas total kasbon per periode = persen dari gaji pokok (0 = tanpa batas). */
    public static function limitFor(User $employee): ?int
    {
        $pct = Rules::int('kasbon_max_pct');
        if ($pct <= 0) {
            return null;
        }

        return (int) floor(((int) $employee->base_salary) * $pct / 100);
    }

    public static function usedInPeriod(int $userId, string $month, ?int $exceptId = null): int
    {
        return (int) CashAdvance::active()->where('user_id', $userId)->where('month', $month)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->sum('amount');
    }

    public function record(User $employee, array $data, User $creator): CashAdvance
    {
        $givenAt = substr((string) $data['given_at'], 0, 10);
        if (! $employee->isEmployedOn($givenAt) || (! $employee->active && ! $employee->ended_at)) {
            throw ValidationException::withMessages(['given_at' => 'Karyawan tidak aktif bekerja pada tanggal kasbon tersebut.']);
        }
        $month = PayrollPeriod::monthFor($givenAt);

        // Kunci baris karyawan supaya dua pencatatan bersamaan tidak sama-sama lolos batas.
        return DB::transaction(function () use ($employee, $data, $creator, $month) {
            User::whereKey($employee->id)->lockForUpdate()->first();

            return $this->recordLocked($employee, $data, $creator, $month);
        });
    }

    private function recordLocked(User $employee, array $data, User $creator, string $month): CashAdvance
    {
        $this->assertPeriodOpen($employee->branch_id, $month, 'given_at');

        $amount = (int) $data['amount'];
        $limit = self::limitFor($employee);
        if ($limit !== null) {
            $used = self::usedInPeriod($employee->id, $month);
            if ($used + $amount > $limit) {
                $left = max(0, $limit - $used);
                throw ValidationException::withMessages(['amount' => 'Melebihi batas kasbon '.Rules::int('kasbon_max_pct').'% gaji pokok (Rp'
                    .number_format($limit, 0, ',', '.').' per periode). Sisa yang masih bisa dikasbon: Rp'.number_format($left, 0, ',', '.').'.']);
            }
        }

        $advance = CashAdvance::create([
            'user_id' => $employee->id,
            'branch_id' => $employee->branch_id,
            'month' => $month,
            'given_at' => $data['given_at'],
            'amount' => $amount,
            'reason' => $data['reason'],
            'status' => 'active',
            'recorded_by' => $creator->id,
        ]);

        Audit::record('cash_advance', $advance->id, 'create',
            "Kasbon {$employee->name} Rp".number_format($amount, 0, ',', '.')." ({$data['given_at']}): {$data['reason']}",
            null, ['amount' => $amount, 'month' => $month, 'user_id' => $employee->id]);

        return $advance;
    }

    public function cancel(CashAdvance $advance, string $reason, User $actor): void
    {
        DB::transaction(function () use ($advance, $reason, $actor) {
            $advance = CashAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            $this->cancelLocked($advance, $reason, $actor);
        });
    }

    private function cancelLocked(CashAdvance $advance, string $reason, User $actor): void
    {
        abort_if($advance->status !== 'active', 409, 'Kasbon ini sudah dibatalkan.');
        $this->assertPeriodOpen($advance->branch_id, $advance->month, 'cancel_reason');

        $advance->update([
            'status' => 'cancelled',
            'cancelled_by' => $actor->id,
            'cancelled_at' => now(),
            'cancel_reason' => $reason,
        ]);

        Audit::record('cash_advance', $advance->id, 'cancel', "Kasbon dibatalkan: {$reason}",
            ['status' => 'active', 'amount' => (int) $advance->amount], ['status' => 'cancelled']);
    }

    /** Kasbon tidak bisa diubah setelah payroll periodenya disetujui/dikunci. */
    private function assertPeriodOpen(?int $branchId, string $month, string $field): void
    {
        $closed = PayrollRun::where('branch_id', $branchId)->where('month', $month)
            ->where('status', '!=', 'draft')->exists();
        if ($closed) {
            throw ValidationException::withMessages([$field => 'Payroll periode '.PayrollPeriod::label($month).' sudah disetujui atau dikunci, jadi kasbonnya tidak bisa diubah. Catat di periode berikutnya.']);
        }
    }
}
