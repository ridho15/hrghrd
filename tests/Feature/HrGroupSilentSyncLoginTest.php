<?php

namespace Tests\Feature;

use App\Models\HrGroupLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HrGroupSilentSyncLoginTest extends TestCase
{
    use RefreshDatabase;

    private function enableKeycloakConfig(array $overrides = []): void
    {
        config(array_merge([
            'services.hrgroup.enabled' => true,
            'services.hrgroup.show_sso_button' => false,
            'services.hrgroup.issuer' => 'https://akun.hrgroup.id/realms/hrgroup',
            'services.hrgroup.client_id' => 'hrg-hrd',
            'services.hrgroup.client_secret' => 'hrd_secret_local_2026',
            'services.hrgroup.redirect_uri' => 'https://hrd.hrgroup.id/auth/hr-group/callback',
        ], $overrides));
    }

    private function makeJwt(array $payload): string
    {
        $encode = static fn (array $data): string => rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $encode(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $encode($payload) . '.sig';
    }

    public function test_login_page_hides_sso_button_when_disabled(): void
    {
        $this->enableKeycloakConfig(['services.hrgroup.show_sso_button' => false]);

        $this->get('/login')
            ->assertOk()
            ->assertDontSee('Masuk dengan Akun HR Group (SSO)');
    }

    public function test_silent_sync_creates_admin_user_and_allows_subsequent_local_login(): void
    {
        $this->enableKeycloakConfig();

        $accessToken = $this->makeJwt([
            'sub' => 'kc-sub-ralamzah-001',
            'email' => 'ralamzah@gmail.com',
            'preferred_username' => 'ralamzah',
            'name' => 'Ridho Alamzah',
            'resource_access' => [
                'hrg-hrd' => [
                    'roles' => ['hrd-admin', 'employee:manage', 'payroll:manage'],
                ],
            ],
        ]);

        Http::fake([
            'https://akun.hrgroup.id/realms/hrgroup/protocol/openid-connect/token' => Http::response([
                'access_token' => $accessToken,
                'id_token' => $accessToken,
            ], 200),
        ]);

        $response = $this->post('/login', [
            'login' => 'ralamzah@gmail.com',
            'password' => 'KeycloakSecret123!',
        ]);

        $response->assertRedirect(route('home'));
        $this->assertAuthenticated();

        $user = User::where('email', 'ralamzah@gmail.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('admin', $user->role);
        $this->assertTrue($user->allow_all_branches);
        $this->assertSame(['employee:manage', 'payroll:manage'], $user->capabilities);
        $this->assertTrue(Hash::check('KeycloakSecret123!', $user->password));
        $this->assertSame('kc-sub-ralamzah-001', HrGroupLink::where('user_id', $user->id)->value('hrg_sub'));

        // Login berikutnya memakai hash lokal tanpa memanggil Keycloak lagi
        $this->post('/logout');
        $this->assertGuest();

        Http::fake();

        $this->post('/login', [
            'login' => 'ralamzah@gmail.com',
            'password' => 'KeycloakSecret123!',
        ])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        Http::assertNothingSent();
    }

    public function test_silent_sync_links_existing_branch_employee_case_insensitively_and_preserves_branch(): void
    {
        $this->enableKeycloakConfig();

        $sunriseBranch = $this->createBranch(['name' => 'Sunrise Padel - Permata Hijau', 'code' => 'SP_PH']);
        $employee = $this->createUser([
            'name' => 'Aura Jasmina',
            'username' => 'aura_ph',
            'email' => 'Aura_PH@hrgroup.local',
            'password' => Hash::make('OldLocalPass123!'),
            'role' => 'employee',
            'branch_id' => $sunriseBranch->id,
        ]);

        $accessToken = $this->makeJwt([
            'sub' => 'kc-sub-aura-002',
            'email' => 'aura_ph@hrgroup.local',
            'preferred_username' => 'aura_ph',
            'name' => 'Aura Jasmina',
            'resource_access' => [
                'hrg-hrd' => [
                    'roles' => ['hrd-karyawan', 'attendance:review'],
                ],
            ],
        ]);

        Http::fake([
            'https://akun.hrgroup.id/realms/hrgroup/protocol/openid-connect/token' => Http::response([
                'access_token' => $accessToken,
                'id_token' => $accessToken,
            ], 200),
        ]);

        $this->post('/login', [
            'login' => 'aura_ph@hrgroup.local',
            'password' => 'NewKeycloakPass123!',
        ])->assertRedirect(route('home'));

        $employee->refresh();
        $this->assertAuthenticatedAs($employee);
        $this->assertSame(1, User::where('email', 'like', 'aura_ph@hrgroup.local')->count());
        $this->assertSame($sunriseBranch->id, $employee->branch_id);
        $this->assertSame(['attendance:review'], $employee->capabilities);
        $this->assertSame('kc-sub-aura-002', HrGroupLink::where('user_id', $employee->id)->value('hrg_sub'));
    }

    public function test_existing_local_user_logs_in_without_calling_keycloak(): void
    {
        $this->enableKeycloakConfig();

        $user = $this->createUser([
            'username' => 'sri.wahyuni',
            'email' => 'sri.wahyuni@hrgroup.local',
            'password' => Hash::make('LocalPass123!'),
            'active' => true,
        ]);

        Http::fake();

        $this->post('/login', [
            'login' => 'sri.wahyuni',
            'password' => 'LocalPass123!',
        ])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        Http::assertNothingSent();
    }

    public function test_silent_sync_rejects_locally_deactivated_user(): void
    {
        $this->enableKeycloakConfig();

        $this->createUser([
            'email' => 'inactive.staff@hrgroup.local',
            'password' => Hash::make('OldPass123!'),
            'active' => false,
        ]);

        $accessToken = $this->makeJwt([
            'sub' => 'kc-sub-inactive-003',
            'email' => 'inactive.staff@hrgroup.local',
            'preferred_username' => 'inactive.staff',
            'name' => 'Inactive Staff',
            'resource_access' => ['hrg-hrd' => ['roles' => ['hrd-karyawan']]],
        ]);

        Http::fake([
            'https://akun.hrgroup.id/realms/hrgroup/protocol/openid-connect/token' => Http::response([
                'access_token' => $accessToken,
                'id_token' => $accessToken,
            ], 200),
        ]);

        $this->post('/login', [
            'login' => 'inactive.staff@hrgroup.local',
            'password' => 'KeycloakPass123!',
        ])->assertSessionHasErrors('login');

        $this->assertGuest();
    }

    public function test_silent_sync_handles_invalid_credentials_and_keycloak_outage_gracefully(): void
    {
        $this->enableKeycloakConfig();

        Http::fake([
            'https://akun.hrgroup.id/realms/hrgroup/protocol/openid-connect/token' => Http::sequence()
                ->push(['error' => 'invalid_grant', 'error_description' => 'Invalid user credentials'], 401)
                ->push('Service Unavailable', 503),
        ]);

        $this->post('/login', [
            'login' => 'ralamzah@gmail.com',
            'password' => 'WrongPassword!',
        ])->assertSessionHasErrors('login');
        $this->assertGuest();

        $this->post('/login', [
            'login' => 'ralamzah@gmail.com',
            'password' => 'AnyPassword!',
        ])->assertSessionHasErrors('login');
        $this->assertGuest();
    }

    public function test_silent_sync_shows_friendly_message_when_keycloak_account_not_fully_set_up(): void
    {
        $this->enableKeycloakConfig();

        Http::fake([
            'https://akun.hrgroup.id/realms/hrgroup/protocol/openid-connect/token' => Http::response([
                'error' => 'invalid_grant',
                'error_description' => 'Account is not fully set up',
            ], 400),
        ]);

        $response = $this->post('/login', [
            'login' => 'new.staff@hrgroup.local',
            'password' => 'TempPass123!',
        ]);

        $response->assertSessionHasErrors('login');
        $this->assertStringContainsString('pengaturan kata sandi awal', session('errors')->first('login'));
        $this->assertGuest();
    }

    public function test_silent_sync_skips_localhost_issuer_in_production(): void
    {
        $this->enableKeycloakConfig([
            'services.hrgroup.issuer' => 'http://localhost:8080/realms/hrgroup',
        ]);
        $this->app['env'] = 'production';

        Http::fake();

        $this->withSession(['_token' => 'test-csrf'])->post('/login', [
            '_token' => 'test-csrf',
            'login' => 'ralamzah@gmail.com',
            'password' => 'Secret123!',
        ])->assertSessionHasErrors('login');

        $this->assertGuest();
        Http::assertNothingSent();
    }
}
