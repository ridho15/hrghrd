<?php

namespace Tests\Feature;

use App\Services\PayrollCalculator;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Payroll hanya untuk karyawan yang benar: tanpa akun nonaktif tanpa tanggal
 * berhenti, tanpa data uji, dan tanpa gaji yang sudah dibayar di luar sistem.
 */
class PayrollHygieneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-25 10:00:00');
    }

    public function test_inactive_without_end_date_and_test_data_are_excluded(): void
    {
        $branch = $this->createBranch();
        $active = $this->createUser(['name' => 'Aktif', 'branch_id' => $branch->id]);
        $this->createUser(['name' => 'Rahmanda', 'branch_id' => $branch->id, 'active' => false]);
        $resigned = $this->createUser(['name' => 'Resign Tengah', 'branch_id' => $branch->id, 'active' => false, 'ended_at' => '2026-11-30']);
        $this->createUser(['name' => 'Test Data', 'branch_id' => $branch->id, 'is_test' => true]);
        $testBranch = $this->createBranch(['name' => 'TEST', 'is_test' => true]);
        $this->createUser(['branch_id' => $testBranch->id]);

        $service = app(PayrollService::class);
        $this->assertEqualsCanonicalizing([$active->id, $resigned->id], $service->employeesFor($branch->id, '2026-12')->pluck('id')->all());
        $this->assertSame([], $service->employeesFor($testBranch->id, '2026-12')->pluck('id')->all());
        $this->assertNotContains('Karyawan nonaktif tanpa tanggal akhir kerja', $service->blockers($branch->id, '2026-12'));

        $notes = implode(' ', $service->excludedNotes($branch->id));
        $this->assertStringContainsString('Rahmanda', $notes);
        $this->assertStringContainsString('Test Data', $notes);

        $this->actingAsAdmin();
        $this->get('/payroll?branch_id=' . $branch->id)->assertOk()->assertSee('Tidak ikut payroll cabang ini')->assertDontSee('>TEST<', false);
    }

    public function test_paid_outside_the_system_is_not_paid_twice_and_can_be_undone(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['name' => 'Syahrul', 'branch_id' => $branch->id, 'base_salary' => 4000000]);
        $this->assertSame(4000000, app(PayrollCalculator::class)->calculate($emp, '2026-12')['net']);

        $this->post('/payroll/paid-outside', ['user_id' => $emp->id, 'month' => '2026-12', 'reason' => 'Transfer manual 25 Nov', 'amount_paid' => 4000000])
            ->assertSessionHas('ok');
        $d = app(PayrollCalculator::class)->calculate($emp, '2026-12');
        $this->assertSame(0, $d['net']);
        $this->assertSame(0, $d['prorated_base']);
        $this->assertSame('Transfer manual 25 Nov', $d['paid_outside']['reason']);
        $this->get('/payroll?branch_id=' . $branch->id . '&month=2026-12')->assertSee('Dibayar di luar sistem');

        $this->post('/payroll/paid-outside', ['user_id' => $emp->id, 'month' => '2026-12', 'undo' => 1])->assertSessionHas('ok');
        $this->assertSame(4000000, app(PayrollCalculator::class)->calculate($emp, '2026-12')['net']);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'payroll_exclusion', 'action' => 'undo_paid_outside']);
    }

    public function test_branch_and_person_forms_save_the_flags(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $this->get("/branches/{$branch->id}/edit")->assertOk()->assertSee('Potong denda telat')->assertSee('Cabang uji (data tes)');
        $person = $this->createUser(['branch_id' => $branch->id]);
        $this->get("/people/{$person->id}/edit")->assertOk()->assertSee('Akun uji (data tes)');
    }
}
