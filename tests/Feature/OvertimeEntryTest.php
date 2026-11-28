<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\OvertimeEntry;
use App\Models\OvertimeRule;
use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lembur per hari (jam mulai, jam selesai, alasan) dengan persetujuan, dan
 * tarif per cabang/jabatan. Periode payroll: 21 s.d. 20.
 */
class OvertimeEntryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-25 10:00:00');
    }

    private function post_(array $data)
    {
        return $this->from('/overtime')->post('/overtime', $data + ['start_time' => '08:00', 'end_time' => '15:00', 'reason' => 'Backup cuti Fikri']);
    }

    public function test_admin_records_and_approves_a_7_hour_longshift_paid_10000_per_hour(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch(['name' => 'Sunrise']);
        $emp = $this->createUser(['branch_id' => $branch->id, 'base_salary' => 3000000]);

        $this->post_(['user_id' => $emp->id, 'date' => '2026-11-22', 'approve_now' => 1])->assertSessionHasNoErrors();
        $entry = OvertimeEntry::firstOrFail();
        $this->assertSame('approved', $entry->status);
        $this->assertSame(420, $entry->minutes);

        $pay = app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12');
        // Pengaturan umum: Rp10.000/jam penuh, batas harian 240 menit.
        $this->assertSame(240, $pay['overtime_minutes']);
        $this->assertSame(40000, $pay['overtime_pay']);

        // Aturan cabang Sunrise: tanpa batas harian (longshift).
        OvertimeRule::create(['branch_id' => $branch->id, 'rate_per_hour' => 10000, 'max_daily_minutes' => 0]);
        $pay = app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12');
        $this->assertSame(420, $pay['overtime_minutes']);
        $this->assertSame(70000, $pay['overtime_pay']);
        $this->assertStringContainsString('Backup cuti Fikri', $pay['overtime_sources'][0]['description']);
    }

    public function test_position_rule_beats_branch_rule_and_combined_rule_beats_both(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        OvertimeRule::create(['branch_id' => $branch->id, 'rate_per_hour' => 12000, 'max_daily_minutes' => 0]);
        $this->post_(['user_id' => $emp->id, 'date' => '2026-11-22', 'start_time' => '17:00', 'end_time' => '19:00', 'approve_now' => 1]);

        $calc = fn () => app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12')['overtime_pay'];
        $this->assertSame(24000, $calc());
        OvertimeRule::create(['position_id' => $emp->position_id, 'rate_per_hour' => 15000, 'max_daily_minutes' => 0]);
        $this->assertSame(30000, $calc());
        OvertimeRule::create(['branch_id' => $branch->id, 'position_id' => $emp->position_id, 'rate_per_hour' => 20000, 'max_daily_minutes' => 0]);
        $this->assertSame(40000, $calc());
    }

    public function test_employee_request_waits_for_approval_and_blocks_nothing_until_approved(): void
    {
        $branch = $this->createBranch();
        $manager = $this->createUser(['role' => 'manager', 'branch_id' => $branch->id]);
        $emp = $this->createUser(['branch_id' => $branch->id]);

        $this->actingAs($emp);
        $this->post_(['user_id' => $emp->id, 'date' => '2026-11-23', 'approve_now' => 1])->assertSessionHasNoErrors();
        $entry = OvertimeEntry::firstOrFail();
        $this->assertSame('pending', $entry->status, 'karyawan tidak bisa menyetujui sendiri');
        $this->assertSame(0, app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12')['overtime_pay']);

        $other = $this->createUser(['branch_id' => $branch->id]);
        $this->actingAs($other)->from('/overtime')->post("/overtime/{$entry->id}/decide", ['decision' => 'approve'])->assertSessionHasErrors('overtime');
        $this->assertSame('pending', $entry->fresh()->status);

        $this->actingAs($manager)->from('/overtime')->post("/overtime/{$entry->id}/decide", ['decision' => 'reject'])->assertSessionHasErrors();
        $this->actingAs($manager)->post("/overtime/{$entry->id}/decide", ['decision' => 'approve'])->assertRedirect();
        $this->assertSame('approved', $entry->fresh()->status);
        $this->assertSame(70000 - 30000, app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12')['overtime_pay']);
    }

    public function test_overlap_future_and_resigned_inputs_are_rejected(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $gone = $this->createUser(['branch_id' => $branch->id, 'ended_at' => '2026-11-15']);

        $this->post_(['user_id' => $emp->id, 'date' => '2026-11-22']);
        $this->post_(['user_id' => $emp->id, 'date' => '2026-11-22', 'start_time' => '14:00', 'end_time' => '16:00'])->assertSessionHasErrors();
        $this->post_(['user_id' => $emp->id, 'date' => '2026-11-30'])->assertSessionHasErrors();
        $this->post_(['user_id' => $gone->id, 'date' => '2026-11-22'])->assertSessionHasErrors();
        $this->post_(['user_id' => $emp->id, 'date' => '2026-11-23', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(1, OvertimeEntry::count());
    }

    public function test_overnight_entry_and_pending_entries_block_payroll(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $this->post_(['user_id' => $emp->id, 'date' => '2026-11-22', 'start_time' => '22:00', 'end_time' => '02:00']);
        $this->assertSame(240, OvertimeEntry::firstOrFail()->minutes);

        $this->assertContains('Input lembur belum diputuskan', app(\App\Services\PayrollService::class)->blockers($branch->id, '2026-12'));
    }

    public function test_checkout_overtime_is_not_paid_twice_on_a_day_with_an_entry(): void
    {
        $admin = $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $shift = $this->createShift($emp, $branch, ['start_at' => '2026-11-22 08:00:00', 'end_at' => '2026-11-22 16:00:00']);
        Attendance::create([
            'shift_id' => $shift->id, 'user_id' => $emp->id, 'checkin_at' => '2026-11-22 08:00:00', 'checkout_at' => '2026-11-22 19:00:00',
            'status' => 'present', 'late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 90, 'overtime_approved_by' => $admin->id,
        ]);
        $this->assertSame(10000, app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12')['overtime_pay']);

        $this->post_(['user_id' => $emp->id, 'date' => '2026-11-22', 'start_time' => '16:00', 'end_time' => '19:00', 'approve_now' => 1]);
        $pay = app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12');
        $this->assertSame(30000, $pay['overtime_pay']);
        $this->assertCount(1, $pay['overtime_sources']);
    }

    public function test_overtime_page_renders_for_admin_and_employee(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $this->actingAs($emp)->get('/overtime')->assertOk()->assertSee('Catat lembur');
        $this->actingAsAdmin();
        $this->get('/overtime?branch_id=' . $branch->id)->assertOk()->assertSee('Tarif lembur per cabang atau jabatan');
        $this->post('/overtime/rules', ['branch_id' => $branch->id, 'rate_per_hour' => 10000, 'max_daily_minutes' => 0])->assertRedirect();
        $this->assertSame(0, OvertimeRule::firstOrFail()->max_daily_minutes);
    }
}
