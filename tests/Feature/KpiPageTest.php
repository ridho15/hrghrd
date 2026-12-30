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
                && hash_equals(hash_hmac('sha256', $ts . "\nGET\n" . $path . "\n" . hash('sha256', ''), 'rahasia'), $request->header('X-HRG-Signature')[0]);
        });
    }

    public function test_fast_social_replies_from_lrmsmm_add_a_part_and_a_bonus(): void
    {
        config(['services.time_tracking.url' => null,
            'services.lrmsmm_kpi.url' => 'https://smm.example.test', 'services.lrmsmm_kpi.secret' => 'rahasia-smm']);
        Http::fake(['smm.example.test/*' => Http::response(['employees' => [
            ['hris_user_id' => $this->ddoseEmp->id, 'email' => 'x@example.test', 'replies' => 14, 'scored_replies' => 12, 'kpi_points' => 72, 'within_5_minutes' => 5, 'median_response_seconds' => 420, 'score' => 60.0],
            ['hris_user_id' => null, 'email' => strtoupper($this->limitlessEmp->email), 'replies' => 2, 'scored_replies' => 2, 'kpi_points' => 20, 'within_5_minutes' => 2, 'median_response_seconds' => 60, 'score' => 100.0],
        ]])]);

        $this->actingAsAdmin();
        $res = $this->get('/kpi')->assertOk()->assertSee('balas chat cepat');
        $rows = collect($res->viewData('result')['rows']);

        // (50*75 + 20*66,67 + 30*60) / 100 = 68,8; bonus 72/20 = 3,6 -> 72,4
        $vanessa = $rows->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertSame(60.0, $vanessa['parts']['social']);
        $this->assertSame(3.6, $vanessa['social_bonus']);
        $this->assertSame(72.4, $vanessa['score']);
        $res->assertSee('+3,6 balas cepat', false);

        // Dicocokkan lewat email (belum ter-link id HRD); tanpa jadwal tetap null.
        $fikri = $rows->firstWhere('user_id', $this->limitlessEmp->id);
        $this->assertSame(100.0, $fikri['parts']['social']);
        $this->assertSame(1.0, $fikri['social_bonus']);

        Http::assertSent(function ($request) {
            $ts = $request->header('X-HRG-Timestamp')[0];
            $path = '/integrations/hrd/reply-kpi?fromDate=2026-11-21&toDate=2026-12-20';

            return str_ends_with($request->url(), $path)
                && hash_equals(hash_hmac('sha256', $ts . '.' . $path, 'rahasia-smm'), $request->header('X-HRG-Signature')[0]);
        });
    }

    public function test_score_stays_at_most_100_with_the_bonus(): void
    {
        config(['services.time_tracking.url' => null,
            'services.lrmsmm_kpi.url' => 'https://smm.example.test', 'services.lrmsmm_kpi.secret' => 'rahasia-smm']);
        Http::fake(['smm.example.test/*' => Http::response(['employees' => [
            ['hris_user_id' => $this->ddoseEmp->id, 'replies' => 80, 'scored_replies' => 80, 'kpi_points' => 800, 'within_5_minutes' => 80, 'median_response_seconds' => 30, 'score' => 100.0],
        ]])]);
        $this->actingAsAdmin();
        $row = collect($this->get('/kpi')->assertOk()->viewData('result')['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertSame(10.0, $row['social_bonus']);
        // (50*75 + 20*66,67 + 30*100)/100 = 80,8 + 10 = 90,8
        $this->assertSame(90.8, $row['score']);
    }

    public function test_lrmsmm_outage_leaves_the_kpi_without_the_social_part(): void
    {
        config(['services.time_tracking.url' => null,
            'services.lrmsmm_kpi.url' => 'https://smm.example.test', 'services.lrmsmm_kpi.secret' => 'rahasia-smm']);
        Http::fake(['smm.example.test/*' => Http::response(['error' => 'down'], 503)]);
        $this->actingAsAdmin();
        $row = collect($this->get('/kpi')->assertOk()->viewData('result')['rows'])->firstWhere('user_id', $this->ddoseEmp->id);
        $this->assertNull($row['parts']['social']);
        $this->assertSame(0.0, $row['social_bonus']);
        $this->assertSame(72.6, $row['score']);
        // Gagal sementara di-cache 60 detik supaya halaman KPI tidak menunggu timeout berulang.
        $this->get('/kpi')->assertOk();
        Http::assertSentCount(1);
        app(\App\Services\SocialReplyKpiClient::class)->forRange('2026-11-21', '2026-12-20', true);
        Http::assertSentCount(2);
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

    public function test_kpi_supports_search_filters_sorting_and_server_pagination(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(['tt.example.test/*' => Http::response(['employees' => [
            [
                'hris_user_id' => $this->ddoseEmp->id,
                'active_seconds' => 36000,
                'productive_pct' => 80,
                'score' => 90.0,
                'agent_state' => 'online',
                'top_apps' => [['app_name' => 'Code', 'category' => 'productive', 'active_seconds' => 24000]],
                'top_websites' => [['domain' => 'github.com', 'category' => 'productive', 'active_seconds' => 12000]],
            ],
        ]])]);

        for ($i = 1; $i <= 10; $i++) {
            $this->createUser(['name' => sprintf('Karyawan Ekstra %02d', $i), 'branch_id' => $this->ddoseBranch->id]);
        }

        $this->actingAsAdmin();

        // Search filter narrows to matching user and displays website badges
        $this->get('/kpi?search=Vanessa')
            ->assertOk()
            ->assertSee('Vanessa Ddose')
            ->assertSee('github.com')
            ->assertSee('Agent Online')
            ->assertDontSee('Fikri Limitless');

        // Tracker status filter matches online tracked employee only
        $this->get('/kpi?tracker_status=online')
            ->assertOk()
            ->assertSee('Vanessa Ddose')
            ->assertDontSee('Fikri Limitless');

        // Score band attention excludes >= 70 scores
        $this->get('/kpi?score_band=good')
            ->assertOk()
            ->assertDontSee('Vanessa Ddose');

        // Pagination splits 12 total employees across page 1 (10 rows) and page 2 (2 rows)
        $p1 = $this->get('/kpi?sort=name_asc&page=1')->assertOk();
        $this->assertCount(10, $p1->viewData('paginator'));
        $p2 = $this->get('/kpi?sort=name_asc&page=2')->assertOk();
        $this->assertCount(2, $p2->viewData('paginator'));
    }

    public function test_kpi_detail_displays_timeline_websites_and_enforces_rbac(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake(['tt.example.test/api/integration/hris/kpi/employee*' => Http::response([
            'found' => true,
            'range' => ['fromDate' => '2026-11-21', 'toDate' => '2026-12-20'],
            'agent' => ['state' => 'online', 'hostname' => 'WIN-VANESSA', 'last_seen' => '2026-12-13T09:59:00Z'],
            'summary' => [
                'active_seconds' => 36000,
                'idle_seconds' => 1800,
                'keystrokes' => 2400,
                'mouse_moves' => 5100,
                'active_days' => 5,
                'days' => 10,
                'employee' => ['target_hours' => 8],
                'kpi' => ['productivePct' => 85.0, 'activityPct' => 95.2, 'score' => 91.0],
                'productivity' => ['productive' => 30600, 'neutral' => 3600, 'unproductive' => 1800],
                'top_apps' => [['app_name' => 'Code', 'category' => 'productive', 'active_seconds' => 24000]],
                'top_websites' => [['domain' => 'figma.com', 'category' => 'productive', 'active_seconds' => 12000]],
            ],
            'timeline' => [
                [
                    'id' => 1,
                    'started_at' => '2026-12-13T02:00:00Z',
                    'ended_at' => '2026-12-13T02:10:00Z',
                    'active_seconds' => 540,
                    'idle_seconds' => 60,
                    'keystrokes' => 320,
                    'mouse_moves' => 650,
                    'foreground_app' => 'chrome',
                    'website_domain' => 'figma.com',
                    'category' => 'productive',
                    'hostname' => 'WIN-VANESSA',
                ],
                [
                    'id' => 2,
                    'started_at' => '2026-12-12T03:00:00Z',
                    'ended_at' => '2026-12-12T03:10:00Z',
                    'active_seconds' => 480,
                    'idle_seconds' => 120,
                    'keystrokes' => 210,
                    'mouse_moves' => 400,
                    'foreground_app' => 'Code',
                    'website_domain' => null,
                    'category' => 'productive',
                    'hostname' => 'WIN-VANESSA',
                ],
            ],
            'device_sessions' => [
                ['device_label' => 'Kasir Kemang', 'device_code' => 'KMG01PC', 'branch_code' => 'KMG', 'started_at' => '2026-12-13T01:00:00Z', 'ended_at' => null],
            ],
        ])]);

        // Employee can inspect own detail page
        $this->actingAs($this->ddoseEmp);
        $this->get('/kpi/' . $this->ddoseEmp->id)
            ->assertOk()
            ->assertSee('WIN-VANESSA')
            ->assertSee('figma.com')
            ->assertSee('Kasir Kemang')
            ->assertSee('09:00');

        // Activity log search & date filter
        $this->get('/kpi/' . $this->ddoseEmp->id . '?q=figma')
            ->assertOk()
            ->assertSee('figma.com')
            ->assertDontSee('10:00 – 10:10');

        // Employee cannot inspect colleague detail (IDOR -> 403)
        $this->get('/kpi/' . $this->limitlessEmp->id)->assertForbidden();

        // Brand Admin cannot inspect employee outside own brand (IDOR -> 403)
        $this->actingAs($this->ddoseAdmin);
        $this->get('/kpi/' . $this->ddoseEmp->id)->assertOk();
        $this->get('/kpi/' . $this->limitlessEmp->id)->assertForbidden();
    }

    public function test_kpi_categories_sync_with_time_tracking_and_restricts_access(): void
    {
        config(['services.time_tracking.url' => 'https://tt.example.test', 'services.time_tracking.secret' => 'rahasia']);
        Http::fake([
            'tt.example.test/api/integration/hris/categories*' => Http::sequence()
                ->push([
                    'rows' => [
                        ['app_name' => 'figma.com', 'kind' => 'website', 'category' => 'productive', 'active_seconds' => 7200],
                    ],
                    'pagination' => ['page' => 1, 'total_pages' => 1, 'total' => 1],
                ])
                ->push(['ok' => true, 'app_name' => 'figma.com', 'category' => 'unproductive']),
        ]);

        // Non-admin/non-HR denied
        $this->actingAs($this->ddoseEmp);
        $this->get('/kpi/categories')->assertForbidden();
        $this->post('/kpi/categories', ['app_name' => 'figma.com', 'category' => 'unproductive'])->assertForbidden();

        // Admin views & updates category cleanly
        $this->actingAsAdmin();
        $this->get('/kpi/categories')
            ->assertOk()
            ->assertSee('figma.com')
            ->assertSee('Website');

        $this->post('/kpi/categories', ['app_name' => 'figma.com', 'category' => 'unproductive'])
            ->assertRedirect()
            ->assertSessionHas('ok');

        Http::assertSent(function ($request) {
            return str_ends_with($request->url(), '/api/integration/hris/categories')
                && $request->method() === 'POST'
                && $request['app_name'] === 'figma.com'
                && $request['category'] === 'unproductive';
        });
    }
}
