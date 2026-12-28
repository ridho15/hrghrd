<?php

namespace Tests\Feature;

use App\Models\PayrollRun;
use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Kasbon dicatat HR/Super Admin, dipotong penuh di periode payroll tanggal
 * kasbonnya, dan dibatasi persen gaji pokok.
 */
class CashAdvanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
    }

    public function test_hr_records_kasbon_and_it_is_deducted_in_its_payroll_period(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['name' => 'Vanessa', 'branch_id' => $branch->id, 'base_salary' => 4000000]);

        // 22 Des jatuh di periode Januari 2027 (21 Des - 20 Jan); 15 Des di periode Desember.
        $this->post('/kasbon', ['user_id' => $emp->id, 'given_at' => '2026-12-15', 'amount' => 500000, 'reason' => 'Berobat'])
            ->assertSessionHasNoErrors()->assertSessionHas('ok');
        $this->post('/kasbon', ['user_id' => $emp->id, 'given_at' => '2026-12-22', 'amount' => 300000, 'reason' => 'Sewa kos'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('cash_advances', ['user_id' => $emp->id, 'month' => '2026-12', 'amount' => 500000]);
        $this->assertDatabaseHas('cash_advances', ['user_id' => $emp->id, 'month' => '2027-01', 'amount' => 300000]);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'cash_advance', 'action' => 'create']);

        $d = app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12');
        $this->assertSame(500000, $d['cash_advance_total']);
        $this->assertSame(500000, $d['kasbon_total']);
        $this->assertSame(4000000, $d['gross_before_advance']);
        $this->assertSame(3500000, $d['net']);

        $this->get('/payroll?branch_id=' . $branch->id . '&month=2026-12')->assertOk()
            ->assertSee('Sisa yang harus ditransfer')
            ->assertSee('Rp3.500.000')
            ->assertSee('kasbon Rp500.000 yang sudah dibayar', false);
        $this->get('/payroll/slip/' . $emp->id . '?branch_id=' . $branch->id . '&month=2026-12')->assertOk()
            ->assertSee('Kasbon 15 Des 2026')->assertSee('Berobat');
        $this->get('/kasbon?month=2026-12')->assertOk()->assertSee('Vanessa')->assertSee('Rp500.000')->assertSee('Lihat sisa gaji');
    }

    public function test_limit_is_a_percentage_of_base_salary_per_period(): void
    {
        $this->actingAsAdmin();
        $emp = $this->createUser(['base_salary' => 4000000]);

        $this->post('/kasbon', ['user_id' => $emp->id, 'given_at' => '2026-12-10', 'amount' => 1500000, 'reason' => 'A'])->assertSessionHasNoErrors();
        $this->post('/kasbon', ['user_id' => $emp->id, 'given_at' => '2026-12-11', 'amount' => 600000, 'reason' => 'B'])
            ->assertSessionHasErrors('amount');
        $this->assertStringContainsString('Rp500.000', session('errors')->first('amount'));
        $this->post('/kasbon', ['user_id' => $emp->id, 'given_at' => '2026-12-11', 'amount' => 500000, 'reason' => 'B'])->assertSessionHasNoErrors();

        DB::table('settings')->updateOrInsert(['key' => 'kasbon_max_pct'], ['value' => '0']);
        $this->post('/kasbon', ['user_id' => $emp->id, 'given_at' => '2026-12-12', 'amount' => 5000000, 'reason' => 'C'])->assertSessionHasNoErrors();
    }

    public function test_cancel_stops_the_deduction_and_is_audited(): void
    {
        $this->actingAsAdmin();
        $emp = $this->createUser(['base_salary' => 4000000]);
        $this->post('/kasbon', ['user_id' => $emp->id, 'given_at' => '2026-12-10', 'amount' => 400000, 'reason' => 'A']);
        $id = DB::table('cash_advances')->value('id');

        $this->post("/kasbon/{$id}/cancel", [])->assertSessionHasErrors('cancel_reason');
        $this->post("/kasbon/{$id}/cancel", ['cancel_reason' => 'Salah input'])->assertSessionHas('ok');

        $this->assertSame(4000000, app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12')['net']);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'cash_advance', 'action' => 'cancel']);
    }

    public function test_approved_period_cannot_get_new_or_cancelled_kasbon(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id, 'base_salary' => 4000000]);
        $this->post('/kasbon', ['user_id' => $emp->id, 'given_at' => '2026-12-10', 'amount' => 400000, 'reason' => 'A']);
        $id = DB::table('cash_advances')->value('id');
        PayrollRun::create(['branch_id' => $branch->id, 'month' => '2026-12', 'status' => 'approved']);

        $this->post('/kasbon', ['user_id' => $emp->id, 'given_at' => '2026-12-12', 'amount' => 100000, 'reason' => 'B'])
            ->assertSessionHasErrors('given_at');
        $this->post("/kasbon/{$id}/cancel", ['cancel_reason' => 'Telat'])->assertSessionHasErrors('cancel_reason');
        $this->assertSame(1, DB::table('cash_advances')->where('status', 'active')->count());
    }

    public function test_only_hr_records_and_employees_see_only_their_own(): void
    {
        $branch = $this->createBranch();
        $other = $this->createUser(['name' => 'Orang Lain', 'branch_id' => $branch->id, 'base_salary' => 4000000]);
        $me = $this->actingAsEmployee($branch);
        $me->update(['base_salary' => 3000000]);
        DB::table('cash_advances')->insert([
            ['user_id' => $me->id, 'branch_id' => $branch->id, 'month' => '2026-12', 'given_at' => '2026-12-05', 'amount' => 250000, 'reason' => 'Punya saya', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $other->id, 'branch_id' => $branch->id, 'month' => '2026-12', 'given_at' => '2026-12-05', 'amount' => 700000, 'reason' => 'Punya orang', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->get('/kasbon?month=2026-12')->assertOk()
            ->assertSee('Punya saya')->assertDontSee('Punya orang')
            ->assertSee('Rp1.250.000')   // sisa batas: 50% x 3 jt - 250 rb
            ->assertDontSee('Catat kasbon');
        $this->post('/kasbon', ['user_id' => $me->id, 'given_at' => '2026-12-10', 'amount' => 100000, 'reason' => 'X'])->assertForbidden();
        $id = DB::table('cash_advances')->where('user_id', $me->id)->value('id');
        $this->post("/kasbon/{$id}/cancel", ['cancel_reason' => 'X'])->assertForbidden();

        $this->actingAsManager($branch);
        $this->post('/kasbon', ['user_id' => $other->id, 'given_at' => '2026-12-10', 'amount' => 100000, 'reason' => 'X'])->assertForbidden();
    }

    public function test_settings_save_the_limit(): void
    {
        $this->actingAsAdmin();
        $this->get('/settings')->assertOk()->assertSee('Batas Kasbon');
    }
}
