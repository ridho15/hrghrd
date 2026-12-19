<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Support\LoginRateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ResetRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_login_rate_limit_locks_account_and_admin_reset_unlocks_it(): void
    {
        $branch = $this->createBranch();
        $employee = $this->createUser([
            'email' => 'pegawai.limit@hrg.test',
            'username' => 'pegawai_limit',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'employee',
            'branch_id' => $branch->id,
            'active' => true,
        ]);
        $otherEmployee = $this->createUser([
            'email' => 'pegawai.lain@hrg.test',
            'username' => 'pegawai_lain',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'employee',
            'branch_id' => $branch->id,
            'active' => true,
        ]);

        for ($i = 0; $i < LoginRateLimiter::WEB_MAX_ATTEMPTS; $i++) {
            $this->post('/login', [
                'login' => 'pegawai_limit',
                'password' => 'WrongPassword!',
            ])->assertSessionHasErrors('login');
        }

        // Akun terkunci meski mencoba dengan password benar.
        $this->assertTrue(LoginRateLimiter::isRateLimited($employee));
        $this->post('/login', [
            'login' => 'pegawai.limit@hrg.test',
            'password' => 'SecretPass123!',
        ])->assertSessionHasErrors('login');
        $this->assertGuest();

        // Akun lain di IP yang sama tetap bisa login.
        $this->post('/login', [
            'login' => 'pegawai_lain',
            'password' => 'SecretPass123!',
        ])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($otherEmployee);
        $this->post('/logout');
        $this->assertGuest();

        // Admin melihat badge "Rate Limit Terkunci" dan mereset rate limit pegawai.
        $admin = $this->actingAsAdmin();
        $this->get('/people')->assertOk()->assertSee('Rate Limit Terkunci');
        $this->get("/people/{$employee->id}")->assertOk()->assertSee('Rate Limit Terkunci');

        $this->post("/people/{$employee->id}/reset-rate-limit")
            ->assertRedirect()
            ->assertSessionHas('ok');

        $this->assertFalse(LoginRateLimiter::isRateLimited($employee));
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'subject_type' => 'user',
            'subject_id' => $employee->id,
            'action' => 'reset_rate_limit',
        ]);

        auth()->logout();
        $this->post('/login', [
            'login' => 'pegawai_limit',
            'password' => 'SecretPass123!',
        ])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($employee);
    }

    public function test_api_login_rate_limit_returns_429_and_admin_reset_clears_all_user_buckets(): void
    {
        $employee = $this->createUser([
            'email' => 'mobile.limit@hrg.test',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'employee',
            'active' => true,
        ]);

        for ($i = 0; $i < LoginRateLimiter::API_MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'mobile.limit@hrg.test',
                'password' => 'WrongPassword!',
                'device_name' => 'Android Test',
            ])->assertStatus(422);
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'mobile.limit@hrg.test',
            'password' => 'SecretPass123!',
            'device_name' => 'Android Test',
        ])->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('success', false);

        // Penuhi juga bucket throttle device/reset untuk akun yang sama.
        $token = $employee->createToken('Android Test', ['employee'])->plainTextToken;
        for ($i = 0; $i < 5; $i++) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/auth/device/reset', ['password' => 'WrongPassword!'])
                ->assertStatus(422);
        }
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/auth/device/reset', ['password' => 'WrongPassword!'])
            ->assertStatus(429);

        $this->actingAsAdmin();
        $this->post("/people/{$employee->id}/reset-rate-limit")
            ->assertRedirect()
            ->assertSessionHas('ok');

        $this->assertFalse(LoginRateLimiter::isRateLimited($employee));

        // Login API kembali berhasil.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'mobile.limit@hrg.test',
            'password' => 'SecretPass123!',
            'device_name' => 'Android Test',
        ])->assertStatus(200)->assertJsonPath('success', true);

        // Bucket device/reset juga sudah bersih.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/auth/device/reset', ['password' => 'WrongPassword!'])
            ->assertStatus(422);
    }

    public function test_bulk_reset_rate_limit_and_rbac_boundaries(): void
    {
        $brandA = Brand::create(['code' => 'BRA', 'name' => 'Brand A', 'active' => true]);
        $brandB = Brand::create(['code' => 'BRB', 'name' => 'Brand B', 'active' => true]);
        $branchA = $this->createBranch(['brand_id' => $brandA->id]);
        $branchB = $this->createBranch(['brand_id' => $brandB->id]);

        $empA = $this->createUser([
            'email' => 'emp.a@hrg.test',
            'password' => Hash::make('SecretPass123!'),
            'branch_id' => $branchA->id,
        ]);
        $empB = $this->createUser([
            'email' => 'emp.b@hrg.test',
            'password' => Hash::make('SecretPass123!'),
            'branch_id' => $branchB->id,
        ]);

        // Kunci kedua akun.
        for ($i = 0; $i < LoginRateLimiter::WEB_MAX_ATTEMPTS; $i++) {
            $this->post('/login', ['login' => 'emp.a@hrg.test', 'password' => 'Wrong!']);
            $this->post('/login', ['login' => 'emp.b@hrg.test', 'password' => 'Wrong!']);
        }
        $this->assertTrue(LoginRateLimiter::isRateLimited($empA));
        $this->assertTrue(LoginRateLimiter::isRateLimited($empB));

        // Employee & Manager cabang tidak boleh mereset rate limit.
        $this->actingAsEmployee($branchA);
        $this->post("/people/{$empA->id}/reset-rate-limit")->assertForbidden();
        $this->post('/people/bulk-reset-rate-limit', ['user_ids' => [$empA->id]])->assertForbidden();

        $this->actingAsManager($branchA);
        $this->post("/people/{$empA->id}/reset-rate-limit")->assertForbidden();

        // Brand Admin hanya bisa mereset pegawai brand miliknya sendiri.
        $brandAdmin = $this->createUser([
            'role' => 'brand_admin',
            'brand_id' => $brandA->id,
            'branch_id' => null,
        ]);
        $this->actingAs($brandAdmin);

        $this->post("/people/{$empB->id}/reset-rate-limit")->assertForbidden();
        $this->assertTrue(LoginRateLimiter::isRateLimited($empB));

        // Bulk reset oleh brand admin hanya membersihkan empA (empB diabaikan karena di luar scope).
        $this->post('/people/bulk-reset-rate-limit', ['user_ids' => [$empA->id, $empB->id]])
            ->assertRedirect()
            ->assertSessionHas('ok');
        $this->assertFalse(LoginRateLimiter::isRateLimited($empA));
        $this->assertTrue(LoginRateLimiter::isRateLimited($empB));

        // Super Admin mereset empB via bulk.
        $this->actingAsAdmin();
        $this->post('/people/bulk-reset-rate-limit', ['user_ids' => [$empB->id]])
            ->assertRedirect()
            ->assertSessionHas('ok');
        $this->assertFalse(LoginRateLimiter::isRateLimited($empB));
    }

    public function test_successful_login_clears_previous_failed_attempts(): void
    {
        $employee = $this->createUser([
            'email' => 'recover@hrg.test',
            'password' => Hash::make('SecretPass123!'),
            'active' => true,
        ]);

        for ($i = 0; $i < LoginRateLimiter::WEB_MAX_ATTEMPTS - 1; $i++) {
            $this->post('/login', ['login' => 'recover@hrg.test', 'password' => 'Wrong!'])
                ->assertSessionHasErrors('login');
        }

        $this->post('/login', ['login' => 'recover@hrg.test', 'password' => 'SecretPass123!'])
            ->assertRedirect(route('home'));
        $this->post('/logout');

        // Setelah login sukses, kuota 5 percobaan kembali penuh.
        for ($i = 0; $i < LoginRateLimiter::WEB_MAX_ATTEMPTS - 1; $i++) {
            $this->post('/login', ['login' => 'recover@hrg.test', 'password' => 'Wrong!'])
                ->assertSessionHasErrors('login');
        }
        $this->assertFalse(LoginRateLimiter::isRateLimited($employee));
    }

    public function test_admin_reset_rate_limit_forwards_hmac_signed_request_to_dailydose(): void
    {
        config([
            'services.hrgroup.dailydose_url' => 'https://dailydose.test',
            'services.hrgroup.dailydose_secret' => 'bridge-secret-123',
        ]);

        Http::fake([
            'https://dailydose.test/api/v1/integrations/hr-group/reset-rate-limit' => Http::response([
                'ok' => true,
                'matchedUsers' => 1,
                'clearedSubjectKeys' => 2,
                'clearedOriginKeys' => 1,
            ], 200),
        ]);

        $employee = $this->createUser([
            'email' => 'taryuni@hrgroup.local',
            'username' => 'taryuni_untar',
            'active' => true,
        ]);

        $this->actingAsAdmin();
        $this->post("/people/{$employee->id}/reset-rate-limit")
            ->assertRedirect()
            ->assertSessionHas('ok');

        Http::assertSent(function ($request) {
            $ts = $request->header('X-HRG-Timestamp')[0] ?? '';
            $sig = $request->header('X-HRG-Signature')[0] ?? '';
            $expected = hash_hmac('sha256', $ts . '.' . $request->body(), 'bridge-secret-123');

            return $request->url() === 'https://dailydose.test/api/v1/integrations/hr-group/reset-rate-limit'
                && ctype_digit($ts)
                && hash_equals($expected, $sig)
                && ($request['email'] ?? null) === 'taryuni@hrgroup.local'
                && ($request['username'] ?? null) === 'taryuni_untar'
                && ($request['clearOrigin'] ?? null) === true;
        });
    }
}
