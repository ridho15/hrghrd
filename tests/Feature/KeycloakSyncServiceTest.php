<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\HrGroupLink;
use App\Models\User;
use App\Services\HrGroup\AccountResolver;
use App\Services\HrGroup\KeycloakSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KeycloakSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-18 10:00:00');
    }

    private function enableSync(): void
    {
        config([
            'services.hrgroup.sync_enabled' => true,
            'services.hrgroup.portal_url' => 'https://admin.hrgroup.test',
            'services.hrgroup.sync_secret' => 'hrg_sync_test_secret_64_chars_example_value_1234567890',
        ]);
    }

    public function test_sync_all_pushes_brands_units_and_active_staff_while_skipping_candidates(): void
    {
        $ddose = Brand::where('code', 'DDOSE')->firstOrFail();
        $padel = Brand::create(['code' => 'SUNRISE_PADEL', 'name' => 'Sunrise Padel', 'active' => true]);

        $mk = $this->createBranch(['code' => 'MK', 'name' => 'Daily Dose MK', 'brand_id' => $ddose->id]);
        $sg = $this->createBranch(['code' => 'SG', 'name' => 'Sunrise Padel SG', 'brand_id' => $padel->id]);

        $nikky = $this->createUser([
            'name' => 'Nikky',
            'username' => 'nikky_mk',
            'email' => 'nikky@hrgroup.local',
            'branch_id' => $mk->id,
            'role' => 'employee',
            'employment_status' => 'active',
        ]);

        $brandAdmin = $this->createUser([
            'name' => 'Admin Padel',
            'email' => 'admin.padel@hrgroup.local',
            'role' => 'brand_admin',
            'brand_id' => $padel->id,
            'branch_id' => null,
        ]);

        $candidate = $this->createUser([
            'name' => 'Kandidat Rekrutmen',
            'email' => 'kandidat@hrgroup.local',
            'branch_id' => $sg->id,
            'role' => 'employee',
            'employment_status' => 'candidate',
            'active' => false,
        ]);

        $this->enableSync();

        Http::fake(function (HttpClientRequest $req) use ($nikky, $brandAdmin) {
            $body = json_decode($req->body(), true);
            $links = [];
            foreach ($body['users'] ?? [] as $u) {
                if ($u['hrd_user_id'] === $nikky->id) {
                    $links[] = ['hrd_user_id' => $nikky->id, 'hrg_sub' => 'sub-nikky'];
                }
                if ($u['hrd_user_id'] === $brandAdmin->id) {
                    $links[] = ['hrd_user_id' => $brandAdmin->id, 'hrg_sub' => 'sub-padel-admin'];
                }
            }

            return Http::response([
                'success' => true,
                'data' => [
                    'brandsSynced' => count($body['brands'] ?? []),
                    'unitsSynced' => count($body['branches'] ?? []),
                    'created' => count($links),
                    'updated' => 0,
                    'deactivated' => 0,
                    'skipped' => 0,
                    'links' => $links,
                ],
            ], 200);
        });

        $result = app(KeycloakSyncService::class)->syncAll();

        $this->assertTrue($result['ok']);
        $this->assertSame('sub-nikky', HrGroupLink::where('user_id', $nikky->id)->value('hrg_sub'));
        $this->assertSame('sub-padel-admin', HrGroupLink::where('user_id', $brandAdmin->id)->value('hrg_sub'));
        $this->assertNull(HrGroupLink::where('user_id', $candidate->id)->first());

        Http::assertSent(function (HttpClientRequest $req) use ($nikky, $brandAdmin, $candidate) {
            if (! str_ends_with($req->url(), '/api/integration/hrd/sync')) {
                return false;
            }
            $body = json_decode($req->body(), true);
            if (empty($body['users'])) {
                return true;
            }
            $byId = collect($body['users'])->keyBy('hrd_user_id');

            $this->assertArrayNotHasKey($candidate->id, $byId);
            $this->assertSame('DDOSE', $byId[$nikky->id]['brand_code']);
            $this->assertSame('MK', $byId[$nikky->id]['unit_code']);
            $this->assertFalse($byId[$nikky->id]['all_brands']);

            $this->assertSame('SUNRISE_PADEL', $byId[$brandAdmin->id]['brand_code']);
            $this->assertNull($byId[$brandAdmin->id]['unit_code']);

            // Verify HMAC header integrity
            $ts = $req->header('X-HRG-Timestamp')[0] ?? '';
            $sig = $req->header('X-HRG-Signature')[0] ?? '';
            $expected = hash_hmac('sha256', $ts . '.' . $req->body(), config('services.hrgroup.sync_secret'));
            $this->assertSame($expected, $sig);

            return true;
        });
    }

    public function test_branch_transfer_and_resign_trigger_realtime_hooks(): void
    {
        $ddose = Brand::where('code', 'DDOSE')->firstOrFail();
        $mk = $this->createBranch(['code' => 'MK', 'name' => 'Daily Dose MK', 'brand_id' => $ddose->id]);
        $gg = $this->createBranch(['code' => 'GG', 'name' => 'Daily Dose GG', 'brand_id' => $ddose->id]);

        $vita = $this->createUser([
            'name' => 'Vita',
            'email' => 'vita@hrgroup.local',
            'branch_id' => $mk->id,
            'active' => true,
        ]);

        $this->enableSync();
        Http::fake([
            'https://admin.hrgroup.test/api/integration/hrd/sync' => Http::response([
                'success' => true,
                'data' => ['links' => [['hrd_user_id' => $vita->id, 'hrg_sub' => 'sub-vita']]],
            ], 200),
        ]);

        // Pindah cabang MK -> GG
        $vita->update(['branch_id' => $gg->id]);

        // Keluar / Resign -> active = false
        $vita->update(['active' => false]);

        $syncRequests = Http::recorded()->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/api/integration/hrd/sync'))->values();
        $this->assertCount(2, $syncRequests);

        $transferPayload = json_decode($syncRequests[0][0]->body(), true)['users'][0];
        $this->assertSame('GG', $transferPayload['unit_code']);
        $this->assertTrue($transferPayload['active']);

        $resignPayload = json_decode($syncRequests[1][0]->body(), true)['users'][0];
        $this->assertFalse($resignPayload['active']);
    }

    public function test_hrd_login_silently_syncs_credentials_once_until_password_changes(): void
    {
        $branch = $this->createBranch(['code' => 'PIK', 'name' => 'Daily Dose PIK']);
        $fransiska = $this->createUser([
            'name' => 'Fransiska',
            'email' => 'fransiska@hrgroup.local',
            'password' => Hash::make('Rahasia123!'),
            'branch_id' => $branch->id,
            'must_change_password' => false,
            'active' => true,
        ]);

        $this->enableSync();
        Http::fake([
            'https://admin.hrgroup.test/api/integration/hrd/sync' => Http::response([
                'success' => true,
                'data' => ['links' => [['hrd_user_id' => $fransiska->id, 'hrg_sub' => 'sub-fransiska']]],
            ], 200),
            'https://admin.hrgroup.test/api/integration/hrd/sync-credentials' => Http::response([
                'success' => true,
                'data' => ['hrgSub' => 'sub-fransiska'],
            ], 200),
        ]);

        // Login ke-1 -> silent sync credentials dijalankan
        $this->post('/login', ['login' => 'fransiska@hrgroup.local', 'password' => 'Rahasia123!'])
            ->assertRedirect('/');

        $this->assertNotNull(HrGroupLink::where('user_id', $fransiska->id)->value('password_synced_at'));

        // Login ke-2 -> tidak memanggil sync-credentials lagi
        $this->post('/logout');
        $this->post('/login', ['login' => 'fransiska@hrgroup.local', 'password' => 'Rahasia123!'])
            ->assertRedirect('/');

        $credCalls = Http::recorded()->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/sync-credentials'));
        $this->assertCount(1, $credCalls);
    }

    public function test_trigger_sync_endpoint_rejects_invalid_hmac_and_runs_with_valid_hmac(): void
    {
        $this->enableSync();
        Http::fake(['*' => Http::response(['success' => true, 'data' => ['links' => []]], 200)]);

        // Invalid signature -> 401
        $this->postJson('/api/v1/integration/hrgroup/trigger-sync', ['triggered_by' => 'admin-portal'], [
            'X-HRG-Timestamp' => (string) (now()->timestamp * 1000),
            'X-HRG-Signature' => 'deadbeef',
        ])->assertStatus(401);

        // Valid signature -> 200
        $payload = json_encode(['triggered_by' => 'admin-portal']);
        $ts = (string) (now()->timestamp * 1000);
        $sig = hash_hmac('sha256', $ts . '.' . $payload, config('services.hrgroup.sync_secret'));

        $this->call(
            'POST',
            '/api/v1/integration/hrgroup/trigger-sync',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HRG_TIMESTAMP' => $ts,
                'HTTP_X_HRG_SIGNATURE' => $sig,
            ],
            $payload
        )->assertStatus(200)->assertJson(['success' => true]);
    }

    public function test_account_resolver_blocks_candidates_and_preserves_brand_admin_role(): void
    {
        $padel = Brand::create(['code' => 'PADEL', 'name' => 'Padel Test', 'active' => true]);
        $candidate = $this->createUser([
            'email' => 'cand.sso@hrgroup.local',
            'employment_status' => 'candidate',
            'active' => true,
        ]);

        $resolver = app(AccountResolver::class);

        $this->expectExceptionMessage('Kandidat belum memiliki akses');
        try {
            $resolver->resolve(['sub' => 'sub-cand', 'email' => $candidate->email, 'email_verified' => true]);
        } finally {
            $brandAdmin = $this->createUser([
                'email' => 'ba@hrgroup.local',
                'role' => 'brand_admin',
                'brand_id' => $padel->id,
                'branch_id' => null,
                'active' => true,
            ]);
            $resolved = $resolver->resolve([
                'sub' => 'sub-ba',
                'email' => $brandAdmin->email,
                'email_verified' => true,
                'resource_access' => ['hrg-hrd' => ['roles' => ['hrd-manager']]],
            ]);
            $this->assertSame('brand_admin', $resolved->role);
        }
    }
}
