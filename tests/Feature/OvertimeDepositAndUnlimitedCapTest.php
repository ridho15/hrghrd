<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\OvertimeEntry;
use App\Models\OvertimeRule;
use App\Services\PayrollCalculator;
use App\Services\PayrollService;
use App\Support\Rules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OvertimeDepositAndUnlimitedCapTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_settings_accept_zero_as_unlimited_and_deposit_min_minutes(): void
    {
        $this->actingAsAdmin();

        $this->from('/settings')->post('/settings', [
            'late_grace_minutes' => 15,
            'late_unit_minutes' => 15,
            'late_penalty_per_unit' => 10000,
            'late_reject_minutes' => 60,
            'checkin_early_minutes' => 60,
            'checkout_late_hours' => 6,
            'overtime_threshold_minutes' => 90,
            'overtime_calculation_basis' => 'per_hour',
            'overtime_rate_scheme' => 'fixed_amount',
            'overtime_unit_minutes' => 60,
            'overtime_rate_per_unit' => 10000,
            'overtime_max_daily_minutes' => 0,
            'overtime_deposit_min_minutes' => 30,
            'overtime_rounding_mode' => 'floor',
            'leave_notice_days' => 7,
            'sick_paid_days_per_case' => 2,
            'hourly_divisor' => 24,
            'daily_divisor' => 'calendar',
        ])->assertRedirect('/settings')->assertSessionHasNoErrors();

        $this->assertSame(0, Rules::int('overtime_max_daily_minutes'));
        $this->assertSame(30, Rules::int('overtime_deposit_min_minutes'));
        $this->assertSame(450, Rules::overtimeMinutes(450));
        $this->assertSame(0, Rules::overtimeMinutes(89));
    }

    public function test_maria_eva_and_sri_wahyuni_overtime_deposit_within_same_period(): void
    {
        $this->travelTo('2026-12-22 10:00:00');
        $admin = $this->actingAsAdmin();
        $branch = $this->createBranch(['code' => 'SUNRISE']);
        OvertimeRule::create(['branch_id' => $branch->id, 'rate_per_hour' => 10000, 'max_daily_minutes' => 0]);

        $eva = $this->createUser(['name' => 'Maria Eva Reo Welan', 'branch_id' => $branch->id, 'base_salary' => 2500000]);
        $sri = $this->createUser(['name' => 'Sri Wahyuni Lestari', 'branch_id' => $branch->id, 'base_salary' => 3800000]);

        // Maria Eva: 2x lembur (270 mnt = 4,5 jam & 280 mnt = 4 jam 40 mnt) -> total 550 mnt
        // Floor + deposit >= 30 mnt: 4 unit (dep 30) + 4 unit (sisa 40 + dep 30 = 70 -> +1 unit, sisa 10) = 9 unit (Rp90.000)
        OvertimeEntry::create([
            'user_id' => $eva->id, 'branch_id' => $branch->id, 'date' => '2026-12-01',
            'start_at' => '2026-12-01 17:00:00', 'end_at' => '2026-12-01 21:30:00',
            'minutes' => 270, 'reason' => 'Lembur 1', 'status' => 'approved', 'created_by' => $admin->id,
        ]);
        OvertimeEntry::create([
            'user_id' => $eva->id, 'branch_id' => $branch->id, 'date' => '2026-12-05',
            'start_at' => '2026-12-05 17:00:00', 'end_at' => '2026-12-05 21:40:00',
            'minutes' => 280, 'reason' => 'Lembur 2', 'status' => 'approved', 'created_by' => $admin->id,
        ]);

        // Sri Wahyuni: 245 mnt (4 jam 5 mnt) -> sisa 5 mnt (< 30 mnt tidak masuk deposit) = 4 unit (Rp40.000)
        OvertimeEntry::create([
            'user_id' => $sri->id, 'branch_id' => $branch->id, 'date' => '2026-12-02',
            'start_at' => '2026-12-02 17:00:00', 'end_at' => '2026-12-02 21:05:00',
            'minutes' => 245, 'reason' => 'Lembur Sri', 'status' => 'approved', 'created_by' => $admin->id,
        ]);

        $calc = app(PayrollCalculator::class);
        $evaPay = $calc->calculate($eva, '2026-12');
        $sriPay = $calc->calculate($sri, '2026-12');

        $this->assertSame(550, $evaPay['overtime_minutes']);
        $this->assertSame(9, $evaPay['overtime_units']);
        $this->assertSame(90000, $evaPay['overtime_pay']);
        $this->assertSame(0, $evaPay['overtime_deposit_in']);
        $this->assertSame(10, $evaPay['overtime_deposit_out']);

        $this->assertSame(245, $sriPay['overtime_minutes']);
        $this->assertSame(4, $sriPay['overtime_units']);
        $this->assertSame(40000, $sriPay['overtime_pay']);
        $this->assertSame(0, $sriPay['overtime_deposit_out']);

        // Kontrol negatif: bila deposit dimatikan (0), floor murni memberi 4 + 4 = 8 unit (Rp80.000)
        DB::table('settings')->updateOrInsert(['key' => 'overtime_deposit_min_minutes'], ['value' => '0']);
        $evaNoDeposit = $calc->calculate($eva, '2026-12');
        $this->assertSame(8, $evaNoDeposit['overtime_units']);
        $this->assertSame(80000, $evaNoDeposit['overtime_pay']);
    }

    public function test_overtime_deposit_carries_over_across_months_even_when_previous_payroll_is_locked(): void
    {
        $this->travelTo('2027-01-25 10:00:00');
        $admin = $this->actingAsAdmin();
        $branch = $this->createBranch(['code' => 'SUNRISE']);
        DB::table('settings')->updateOrInsert(['key' => 'overtime_max_daily_minutes'], ['value' => '0']);

        $eva = $this->createUser(['name' => 'Maria Eva', 'branch_id' => $branch->id, 'base_salary' => 2500000, 'hired_at' => '2026-10-01']);

        // Periode Desember 2026 (21 Nov - 20 Des): 1x lembur 270 mnt (4 jam 30 mnt) -> 4 unit (Rp40.000), deposit 30 mnt
        $shiftDec = $this->createShift($eva, $branch, ['start_at' => '2026-12-10 08:00:00', 'end_at' => '2026-12-10 17:00:00']);
        Attendance::create([
            'shift_id' => $shiftDec->id, 'user_id' => $eva->id,
            'checkin_at' => '2026-12-10 08:00:00', 'checkout_at' => '2026-12-10 21:30:00',
            'status' => 'present', 'late_minutes' => 0, 'late_units' => 0,
            'overtime_minutes' => 270, 'overtime_approved_by' => $admin->id,
        ]);

        // Periode Januari 2027 (21 Des - 20 Jan): 1x lembur 270 mnt (4 jam 30 mnt)
        // Harus menerima deposit 30 mnt dari Desember sehingga jadi 4 + 1 = 5 unit (Rp50.000), total 9 unit (Rp90.000)
        OvertimeEntry::create([
            'user_id' => $eva->id, 'branch_id' => $branch->id, 'date' => '2027-01-05',
            'start_at' => '2027-01-05 17:00:00', 'end_at' => '2027-01-05 21:30:00',
            'minutes' => 270, 'reason' => 'Lembur Januari', 'status' => 'approved', 'created_by' => $admin->id,
        ]);

        $payrollService = app(PayrollService::class);
        $calc = app(PayrollCalculator::class);

        // Kunci payroll Desember 2026 -> deposit 30 mnt TIDAK boleh hangus
        $payrollService->generate($branch->id, '2026-12', $calc);
        $payrollService->approve($branch->id, '2026-12', $calc, $admin);
        $payrollService->lock($branch->id, '2026-12', $admin);

        $decLine = $calc->calculate($eva, '2026-12');
        $this->assertSame(4, $decLine['overtime_units']);
        $this->assertSame(40000, $decLine['overtime_pay']);
        $this->assertSame(0, $decLine['overtime_deposit_in']);
        $this->assertSame(30, $decLine['overtime_deposit_out']);

        $janLine = $calc->calculate($eva, '2027-01');
        $this->assertSame(30, $janLine['overtime_deposit_in']);
        $this->assertSame(5, $janLine['overtime_units']);
        $this->assertSame(50000, $janLine['overtime_pay']);
        $this->assertSame(0, $janLine['overtime_deposit_out']);

        // Slip gaji Januari menampilkan informasi deposit masuk
        $payrollService->generate($branch->id, '2027-01', $calc);
        $this->get("/payroll/slip/{$eva->id}?month=2027-01")
            ->assertOk()
            ->assertSee('Deposit masuk: 30 mnt');
    }
}
