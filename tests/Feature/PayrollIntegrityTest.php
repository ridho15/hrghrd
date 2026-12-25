<?php

namespace Tests\Feature;

use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Services\CashAdvanceService;
use App\Services\PayrollCalculator;
use App\Services\PayrollService;
use App\Services\ShiftService;
use App\Support\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Celah logika payroll hasil audit: periode terkunci lintas cabang, pindah cabang,
 * perubahan cut-off, kasbon, dan karyawan jam kantor yang tidak pernah absen.
 */
class PayrollIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
    }

    public function test_cutoff_change_does_not_skip_dates_after_a_locked_period(): void
    {
        $branch = $this->createBranch();
        PayrollRun::create(['branch_id' => $branch->id, 'month' => '2026-11', 'status' => 'locked',
            'period_start' => '2026-10-21', 'period_end' => '2026-11-20']);
        DB::table('settings')->updateOrInsert(['key' => 'payroll_cutoff_day'], ['value' => '25']);

        $december = PayrollPeriod::range('2026-12', $branch->id);
        $this->assertSame('2026-11-21', $december['start']->toDateString());
        $this->assertSame('2026-12-25', $december['end']->toDateString());
    }

    public function test_cross_branch_backup_shift_is_locked_by_the_home_branch_payroll(): void
    {
        $this->actingAsAdmin();
        $home = $this->createBranch();
        $other = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $home->id]);
        PayrollRun::create(['branch_id' => $home->id, 'month' => '2026-12', 'status' => 'approved',
            'period_start' => '2026-11-21', 'period_end' => '2026-12-20']);
        $shift = $this->createShift($emp, $other, ['start_at' => '2026-12-10 09:00:00', 'end_at' => '2026-12-10 17:00:00']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Periode payroll sudah disetujui atau dikunci.');
        app(ShiftService::class)->update($shift, ['start_time' => '10:00', 'end_time' => '18:00']);
    }

    public function test_shift_cannot_be_moved_into_a_locked_period(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        PayrollRun::create(['branch_id' => $branch->id, 'month' => '2026-12', 'status' => 'approved',
            'period_start' => '2026-11-21', 'period_end' => '2026-12-20']);
        $shift = $this->createShift($emp, $branch, ['start_at' => '2026-12-28 09:00:00', 'end_at' => '2026-12-28 17:00:00', 'status' => 'draft']);

        try {
            app(ShiftService::class)->update($shift, ['date' => '2026-12-10', 'start_time' => '09:00', 'end_time' => '17:00']);
            $this->fail('Shift berpindah ke periode terkunci.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame('2026-12-28', $shift->fresh()->start_at->toDateString());
    }

    public function test_employee_paid_in_another_branch_is_not_paid_again_after_moving(): void
    {
        $old = $this->createBranch();
        $new = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $old->id, 'base_salary' => 4000000]);
        $run = PayrollRun::create(['branch_id' => $old->id, 'month' => '2026-12', 'status' => 'approved',
            'period_start' => '2026-11-21', 'period_end' => '2026-12-20']);
        PayrollLine::create(['payroll_run_id' => $run->id, 'user_id' => $emp->id, 'breakdown' => '{}', 'net' => 4000000]);

        $emp->update(['branch_id' => $new->id]);
        $ids = app(PayrollService::class)->employeesFor($new->id, '2026-12')->pluck('id')->all();
        $this->assertNotContains($emp->id, $ids);
        $this->assertContains($emp->id, app(PayrollService::class)->employeesFor($new->id, '2027-01')->pluck('id')->all());
    }

    public function test_kasbon_is_refused_outside_employment(): void
    {
        $this->actingAsAdmin();
        $emp = $this->createUser(['base_salary' => 4000000, 'ended_at' => '2026-12-05']);

        $this->expectException(ValidationException::class);
        app(CashAdvanceService::class)->record($emp, ['given_at' => '2026-12-10', 'amount' => 100000, 'reason' => 'X'], auth()->user());
    }

    public function test_negative_net_blocks_approval(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id, 'base_salary' => 1000000]);
        DB::table('settings')->updateOrInsert(['key' => 'kasbon_max_pct'], ['value' => '0']);
        app(CashAdvanceService::class)->record($emp, ['given_at' => '2026-12-10', 'amount' => 1500000, 'reason' => 'X'], auth()->user());

        $this->assertSame(-500000, app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12')['net']);
        $service = app(PayrollService::class);
        $service->generate($branch->id, '2026-12', app(PayrollCalculator::class));
        try {
            $service->approve($branch->id, '2026-12', app(PayrollCalculator::class), auth()->user());
            $this->fail('Payroll minus tetap disetujui.');
        } catch (HttpException $e) {
            $this->assertStringContainsString('minus', $e->getMessage());
        }
    }

    public function test_office_workdays_without_any_record_are_flagged(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id, 'schedule_type' => 'office_hours', 'hired_at' => '2026-12-14']);

        $d = app(PayrollCalculator::class)->calculate($emp->fresh(), '2027-01');
        // 21-22 Des (Senin-Selasa) sudah lewat tanpa absen; 23 Des = hari ini, belum dihitung.
        $this->assertSame(['2026-12-21', '2026-12-22'], $d['office_no_record_dates']);
    }
}
