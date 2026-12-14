<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\OvertimeEntry;
use App\Models\OvertimeRule;
use App\Models\Shift;
use App\Services\AttendanceRecapService;
use App\Services\LeaveService;
use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regresi dari review kode: lembur tanggal 20, wewenang cabang lembur, batas
 * harian per hari, revisi cuti sendiri, slot kosong, lupa pulang lama, rekap
 * lembur tidak dobel, uang training diprorata.
 */
class HrdImprovementsRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-22 10:00:00');
    }

    public function test_overtime_on_the_last_day_of_the_period_is_paid(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $this->post('/overtime', ['user_id' => $emp->id, 'date' => '2026-12-20', 'start_time' => '16:00', 'end_time' => '18:00', 'reason' => 'Stok opname', 'approve_now' => 1])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-12-20', OvertimeEntry::query()->toBase()->value('date'));
        $this->assertSame(20000, app(PayrollCalculator::class)->calculate($emp, '2026-12')['overtime_pay']);
    }

    public function test_employee_cannot_choose_another_branch_rate_and_foreign_manager_cannot_approve(): void
    {
        $home = $this->createBranch();
        $rich = $this->createBranch();
        OvertimeRule::create(['branch_id' => $rich->id, 'rate_per_hour' => 50000, 'max_daily_minutes' => 0]);
        $emp = $this->createUser(['branch_id' => $home->id]);
        $foreignManager = $this->createUser(['role' => 'manager', 'branch_id' => $rich->id]);

        $this->actingAs($emp)->post('/overtime', ['user_id' => $emp->id, 'branch_id' => $rich->id, 'date' => '2026-12-21', 'start_time' => '16:00', 'end_time' => '18:00', 'reason' => 'Lembur']);
        $entry = OvertimeEntry::firstOrFail();
        $this->assertSame($home->id, $entry->branch_id);

        $this->actingAs($foreignManager)->from('/overtime')->post("/overtime/{$entry->id}/decide", ['decision' => 'approve'])->assertSessionHasErrors('overtime');
        $this->assertSame('pending', $entry->fresh()->status);
        $this->actingAs($foreignManager)->post('/overtime', ['user_id' => $emp->id, 'branch_id' => $rich->id, 'date' => '2026-12-21', 'start_time' => '19:00', 'end_time' => '20:00', 'reason' => 'x lembur', 'approve_now' => 1])
            ->assertSessionHasErrors();
        $this->assertSame(1, OvertimeEntry::count());
    }

    public function test_daily_cap_applies_to_the_sum_of_a_days_entries(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        foreach ([['17:00', '21:00'], ['22:00', '02:00']] as [$s, $e]) {
            $this->post('/overtime', ['user_id' => $emp->id, 'date' => '2026-12-21', 'start_time' => $s, 'end_time' => $e, 'reason' => 'Lembur', 'approve_now' => 1]);
        }
        $d = app(PayrollCalculator::class)->calculate($emp, '2027-01');
        $this->assertSame(240, $d['overtime_minutes']);
        $this->assertSame(40000, $d['overtime_pay']);
    }

    public function test_hr_cannot_revise_own_leave(): void
    {
        $branch = $this->createBranch();
        $hr = $this->createUser(['role' => 'hr', 'branch_id' => $branch->id]);
        $leave = LeaveRequest::create(['user_id' => $hr->id, 'created_by' => $hr->id, 'type' => 'izin', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'reason' => 'Urusan keluarga penting', 'status' => 'rejected']);
        LeaveDay::create(['leave_request_id' => $leave->id, 'date' => '2026-12-21', 'status' => 'rejected', 'paid' => false]);

        $this->actingAs($hr);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(LeaveService::class)->revise($leave, $hr, ['2026-12-21'], ['2026-12-21'], 'Ubah sendiri');
    }

    public function test_bulk_correction_ignores_open_slots(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $s1 = $this->createShift($emp, $branch, ['start_at' => '2026-12-21 07:00:00', 'end_at' => '2026-12-21 15:00:00']);
        $slot = Shift::create(['user_id' => null, 'branch_id' => $branch->id, 'start_at' => '2026-12-21 07:00:00', 'end_at' => '2026-12-21 15:00:00', 'status' => 'approved', 'version' => 1]);

        $this->post('/attendance-bulk', ['branch_id' => $branch->id, 'date' => '2026-12-21', 'mode' => 'present', 'reason' => 'Sistem error', 'shift_ids' => [$s1->id, $slot->id]])
            ->assertSessionHas('ok', '1 presensi dikoreksi.');
    }

    public function test_missing_checkout_job_ignores_old_history(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $old = $this->createShift($emp, $branch, ['start_at' => '2026-11-01 07:00:00', 'end_at' => '2026-11-01 15:00:00']);
        Attendance::create(['shift_id' => $old->id, 'user_id' => $emp->id, 'checkin_at' => '2026-11-01 07:00:00', 'status' => 'present', 'late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 0]);

        $this->artisan('hrd:lupa-absen-pulang')->expectsOutputToContain('0 presensi')->assertSuccessful();
        $this->assertDatabaseCount('admin_notifications', 0);
    }

    public function test_recap_overtime_matches_payroll_when_a_day_has_both_sources(): void
    {
        $admin = $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $shift = $this->createShift($emp, $branch, ['start_at' => '2026-12-21 08:00:00', 'end_at' => '2026-12-21 16:00:00']);
        Attendance::create(['shift_id' => $shift->id, 'user_id' => $emp->id, 'checkin_at' => '2026-12-21 08:00:00', 'checkout_at' => '2026-12-21 19:00:00',
            'status' => 'present', 'late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 90, 'overtime_approved_by' => $admin->id]);
        $this->post('/overtime', ['user_id' => $emp->id, 'date' => '2026-12-21', 'start_time' => '16:00', 'end_time' => '19:00', 'reason' => 'Lembur', 'approve_now' => 1]);

        $row = app(AttendanceRecapService::class)->build($branch->id, '2027-01')['rows'][0];
        $this->assertSame(3.0, $row['overtime_hours']);
    }

    public function test_training_allowance_is_prorated_for_a_mid_period_start(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id, 'employment_status' => 'training', 'training_allowance' => 310000, 'hired_at' => '2027-01-06']);

        // Periode Januari 2027 = 21 Des - 20 Jan (31 hari); bekerja 6-20 Jan = 15 hari.
        $this->assertSame(150000, app(PayrollCalculator::class)->calculate($emp, '2027-01')['prorated_base']);
    }
}
