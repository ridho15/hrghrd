<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Brand;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * KPI gabungan presensi HRIS + aktivitas komputer, dibatasi per brand/cabang/karyawan.
 */
class KpiPageTest extends TestCase
{
    use RefreshDatabase;

    private $ddoseBranch;

    private $limitlessBranch;

    private User $ddoseEmp;

    private User $limitlessEmp;

    private User $ddoseAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-13 10:00:00');
        Cache::flush();
        $ddose = Brand::where('code', 'DDOSE')->firstOrFail();
        $limitless = Brand::where('code', 'LIMITLESS')->firstOrFail();
        $this->ddoseBranch = $this->createBranch(['name' => 'Ddose Kemang', 'brand_id' => $ddose->id]);
        $this->limitlessBranch = $this->createBranch(['name' => 'Limitless BSD', 'brand_id' => $limitless->id]);
        $this->ddoseEmp = $this->createUser(['name' => 'Vanessa Ddose', 'branch_id' => $this->ddoseBranch->id]);
        $this->limitlessEmp = $this->createUser(['name' => 'Fikri Limitless', 'branch_id' => $this->limitlessBranch->id]);
        $this->ddoseAdmin = $this->createUser(['name' => 'Admin Ddose', 'role' => 'brand_admin', 'brand_id' => $ddose->id, 'branch_id' => null]);

        // Vanessa: 3 hari masuk (1 telat), 1 alfa.
        foreach (['2026-12-08' => 0, '2026-12-09' => 1, '2026-12-10' => 0] as $date => $late) {
            $shift = $this->createShift($this->ddoseEmp, $this->ddoseBranch, ['start_at' => "{$date} 08:00:00", 'end_at' => "{$date} 16:00:00"]);
            Attendance::create(['shift_id' => $shift->id, 'user_id' => $this->ddoseEmp->id, 'checkin_at' => "{$date} 08:00:00", 'checkout_at' => "{$date} 16:00:00",
                'status' => 'present', 'late_minutes' => $late * 15, 'late_units' => $late, 'overtime_minutes' => 0]);
        }
        $this->createShift($this->ddoseEmp, $this->ddoseBranch, ['start_at' => '2026-12-11 08:00:00', 'end_at' => '2026-12-11 16:00:00']);
    }

    public function test_score_combines_attendance_punctuality_and_computer_activity(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(['tt.example.test/*' => Http::response(['employees' => [
            ['hris_user_id' => $this->ddoseEmp->id, 'active_seconds' => 36000, 'productive_pct' => 80, 'score' => 90.0],
        ]])]);

        $this->actingAsAdmin();
        $res = $this->get('/kpi')->assertOk()->assertSee('Vanessa Ddose')->assertSee('Fikri Limitless');

        // Kehadiran 3/4 = 75, tepat waktu 1 - 1/3 = 66,7, komputer 90 → (50*75 + 20*66,67 + 30*90) / 100 = 77,8
        $row = collect($res->viewData('result')['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertSame(75.0, $row['parts']['attendance']);
        $this->assertSame(66.7, $row['parts']['punctuality']);
        $this->assertSame(90.0, $row['parts']['computer']);
        $this->assertSame(77.8, $row['score']);
        $this->assertSame(10.0, $row['active_hours']);

        Http::assertSent(function ($request) {
            $ts = $request->header('X-HRG-Timestamp')[0];
            $path = '/api/integration/hris/kpi?fromDate=2026-11-21&toDate=2026-12-20';

            return str_ends_with($request->url(), $path)
                && hash_equals(hash_hmac('sha256', $ts . '.' . $path, 'rahasia'), $request->header('X-HRG-Signature')[0]);
        });
    }

    public function test_without_tracker_the_score_uses_attendance_only(): void
    {
        config(['services.time_tracking.url' => null]);
        $this->actingAsAdmin();
        $res = $this->get('/kpi')->assertOk()->assertSee('belum tersedia');
        $row = collect($res->viewData('result')['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertNull($row['parts']['computer']);
        // (50*75 + 20*66,67) / 70 = 72,6
        $this->assertSame(72.6, $row['score']);
    }

    public function test_brand_admin_sees_only_own_brand_and_head_office_can_filter_brands(): void
    {
        $this->actingAs($this->ddoseAdmin);
        $this->get('/kpi')->assertOk()->assertSee('Vanessa Ddose')->assertDontSee('Fikri Limitless');
        $this->get("/kpi?branch_id={$this->limitlessBranch->id}")->assertForbidden();

        $this->actingAsAdmin();
        $limitless = Brand::where('code', 'LIMITLESS')->first();
        $this->get("/kpi?brand_id={$limitless->id}")->assertOk()->assertSee('Fikri Limitless')->assertDontSee('Vanessa Ddose');
    }

    public function test_employee_sees_only_own_kpi(): void
    {
        $this->actingAs($this->ddoseEmp);
        $res = $this->get('/kpi?branch_id=' . $this->limitlessBranch->id)->assertOk()->assertSee('KPI Saya');
        $this->assertSame([$this->ddoseEmp->id], array_column($res->viewData('result')['rows'], 'user_id'));
    }

    public function test_kpi_page_falls_back_to_attendance_when_tracker_returns_server_error(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(['tt.example.test/*' => Http::response(['error' => 'server down'], 500)]);

        $this->actingAsAdmin();
        $res = $this->get('/kpi')->assertOk()->assertSee('belum tersedia');

        $result = $res->viewData('result');
        $this->assertFalse($result['tracker']);
        $row = collect($result['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertNull($row['parts']['computer']);
        $this->assertSame(72.6, $row['score']);
    }

    public function test_kpi_page_falls_back_to_attendance_when_tracker_connection_fails(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        $this->actingAsAdmin();
        $res = $this->get('/kpi')->assertOk()->assertSee('belum tersedia');

        $result = $res->viewData('result');
        $this->assertFalse($result['tracker']);
        $row = collect($result['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertNull($row['parts']['computer']);
        $this->assertSame(72.6, $row['score']);
    }

    public function test_kpi_page_falls_back_when_tracker_returns_malformed_payload(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(['tt.example.test/*' => Http::response(['employees' => 'not-an-array'], 200)]);

        $this->actingAsAdmin();
        $res = $this->get('/kpi')->assertOk()->assertSee('belum tersedia');

        $result = $res->viewData('result');
        $this->assertFalse($result['tracker']);
        $row = collect($result['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertNull($row['parts']['computer']);
        $this->assertSame(72.6, $row['score']);
    }

    public function test_multi_branch_kpi_requests_same_date_range_only_once_when_tracker_fails(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(['tt.example.test/*' => Http::response('unavailable', 503)]);

        $this->actingAsAdmin();
        $this->get('/kpi')->assertOk()->assertSee('belum tersedia');

        Http::assertSentCount(1);
    }

    public function test_kpi_matches_personal_computer_employee_by_email_when_hris_user_id_is_null(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(['tt.example.test/*' => Http::response(['employees' => [
            [
                'hris_user_id' => null,
                'email' => strtoupper($this->ddoseEmp->email),
                'active_seconds' => 18000,
                'productive_pct' => 75,
                'score' => 90.0,
            ],
        ]])]);

        $this->actingAsAdmin();
        $res = $this->get('/kpi')->assertOk();

        $row = collect($res->viewData('result')['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertSame(90.0, $row['parts']['computer']);
        $this->assertSame(5.0, $row['active_hours']);
        $this->assertSame(77.8, $row['score']);
    }

    public function test_kpi_does_not_match_by_email_when_entry_belongs_to_different_hris_user_id(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(['tt.example.test/*' => Http::response(['employees' => [
            [
                'hris_user_id' => $this->limitlessEmp->id + 9999,
                'email' => $this->ddoseEmp->email,
                'active_seconds' => 18000,
                'productive_pct' => 75,
                'score' => 90.0,
            ],
        ]])]);

        $this->actingAsAdmin();
        $res = $this->get('/kpi')->assertOk();

        $row = collect($res->viewData('result')['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertNull($row['parts']['computer']);
        $this->assertSame(72.6, $row['score']);
    }

    public function test_kpi_displays_activity_metrics_and_top_apps_when_provided(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(['tt.example.test/*' => Http::response(['employees' => [
            [
                'hris_user_id' => $this->ddoseEmp->id,
                'active_seconds' => 36000,
                'productive_pct' => 82.5,
                'activity_pct' => 91.0,
                'keystrokes' => 1450,
                'mouse_moves' => 3200,
                'score' => 90.0,
                'top_apps' => [
                    ['app_name' => 'Code', 'category' => 'productive', 'active_seconds' => 24000],
                    ['app_name' => 'excel', 'category' => 'productive', 'active_seconds' => 6000],
                ],
            ],
        ]])]);

        $this->actingAsAdmin();
        $adminRes = $this->get('/kpi')
            ->assertOk()
            ->assertSee('82,5% produktif')
            ->assertSee('1.450 ketikan')
            ->assertSee('Code');

        $row = collect($adminRes->viewData('result')['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertSame(1450, $row['keystrokes']);
        $this->assertSame(3200, $row['mouse_moves']);
        $this->assertSame(91.0, $row['activity_pct']);
        $this->assertCount(2, $row['top_apps']);

        $this->actingAs($this->ddoseEmp);
        $this->get('/kpi')
            ->assertOk()
            ->assertSee('82,5% produktif')
            ->assertSee('1.450 ketikan')
            ->assertSee('3.200 gerak mouse')
            ->assertSee('Code');
    }
}
