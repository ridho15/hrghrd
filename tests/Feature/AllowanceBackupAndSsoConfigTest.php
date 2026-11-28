<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\OvertimeEntry;
use App\Models\PayrollAdjustment;
use App\Services\AttendanceRecapService;
use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tunjangan per kejadian berkategori, backup lintas cabang tercatat di cabang
 * tujuan, pengaman SSO localhost di produksi, dan jabatan Sales.
 */
class AllowanceBackupAndSsoConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-27 10:00:00');
    }

    public function test_adjustments_have_categories_and_signs_follow_the_category(): void
    {
        $this->actingAsAdmin();
        $home = $this->createBranch(['name' => 'Asal']);
        $dest = $this->createBranch(['name' => 'Sunrise']);
        $emp = $this->createUser(['branch_id' => $home->id, 'base_salary' => 3000000]);

        $post = fn (array $d) => $this->from('/payroll')->post('/payroll/adjustment', $d + ['user_id' => $emp->id, 'month' => '2026-12']);
        $post(['category' => 'transport', 'amount' => -50000, 'reason' => 'Uang transport ke pusat'])->assertSessionHasNoErrors();
        $post(['category' => 'kasbon', 'amount' => 200000, 'reason' => 'Kasbon tanggal 10'])->assertSessionHasNoErrors();
        $post(['category' => 'backup', 'amount' => 75000, 'reason' => 'Backup cuti di Sunrise'])->assertSessionHasErrors('branch_id');
        $post(['category' => 'backup', 'amount' => 75000, 'branch_id' => $dest->id, 'event_date' => '2026-11-24', 'reason' => 'Backup cuti di Sunrise'])->assertSessionHasNoErrors();

        $this->assertSame(50000, PayrollAdjustment::where('category', 'transport')->value('amount'));
        $this->assertSame(-200000, PayrollAdjustment::where('category', 'kasbon')->value('amount'));

        $d = app(PayrollCalculator::class)->calculate($emp, '2026-12');
        $this->assertSame(['transport' => 50000, 'kasbon' => -200000, 'backup' => 75000], $d['adjustments_by_category']);
        $this->assertSame(3000000 + 50000 - 200000 + 75000, $d['net']);
    }

    public function test_backup_work_is_recorded_in_the_destination_branch_recap(): void
    {
        $admin = $this->actingAsAdmin();
        $home = $this->createBranch(['name' => 'Asal']);
        $dest = $this->createBranch(['name' => 'Sunrise']);
        $fikri = $this->createUser(['name' => 'Fikri', 'branch_id' => $home->id]);
        $shift = $this->createShift($fikri, $dest, ['start_at' => '2026-11-24 08:00:00', 'end_at' => '2026-11-24 15:00:00']);
        Attendance::create(['shift_id' => $shift->id, 'user_id' => $fikri->id, 'checkin_at' => '2026-11-24 08:00:00', 'checkout_at' => '2026-11-24 15:00:00',
            'status' => 'present', 'late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 0]);
        OvertimeEntry::create(['user_id' => $fikri->id, 'branch_id' => $dest->id, 'date' => '2026-11-24', 'start_at' => '2026-11-24 15:00:00',
            'end_at' => '2026-11-24 17:00:00', 'minutes' => 120, 'reason' => 'Backup cuti', 'status' => 'approved', 'created_by' => $admin->id]);
        PayrollAdjustment::create(['user_id' => $fikri->id, 'month' => '2026-12', 'amount' => 75000, 'category' => 'backup', 'branch_id' => $dest->id, 'reason' => 'Backup cuti', 'created_by' => $admin->id]);

        $backups = app(AttendanceRecapService::class)->backups($dest->id, '2026-12');
        $this->assertSame([['name' => 'Fikri', 'home_branch' => 'Asal', 'days' => 1, 'overtime_hours' => 2.0, 'allowance' => 75000]], $backups);
        $this->assertSame([], app(AttendanceRecapService::class)->backups($home->id, '2026-12'));

        $this->get("/attendance-recap?branch_id={$dest->id}&month=2026-12")->assertOk()->assertSee('Backup dari cabang lain')->assertSee('Fikri');
    }

    public function test_sso_does_not_redirect_to_localhost_in_production(): void
    {
        config(['services.hrgroup.enabled' => true, 'services.hrgroup.issuer' => 'http://localhost:8080/realms/hrgroup']);
        $this->app['env'] = 'production';

        $this->get('/auth/hr-group/redirect')->assertRedirect(route('login'))->assertSessionHas('error');

        config(['services.hrgroup.issuer' => 'https://sso.example.test/realms/hrgroup', 'services.hrgroup.redirect_uri' => 'https://hrd.example.test/auth/hr-group/callback']);
        $res = $this->get('/auth/hr-group/redirect');
        $this->assertStringStartsWith('https://sso.example.test/realms/hrgroup/protocol/openid-connect/auth', $res->headers->get('Location'));
    }

    public function test_sales_position_exists(): void
    {
        $this->assertTrue(DB::table('positions')->whereRaw('lower(name) = ?', ['sales'])->exists());
    }
}
