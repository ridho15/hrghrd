<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Celah hasil audit keamanan: pengambilalihan Super Admin oleh HR, kiosk QR publik,
 * password default, token API saat wajib ganti password, nama berisi skrip.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_cannot_reset_super_admin_password_or_grant_admin_role(): void
    {
        $admin = $this->createUser(['role' => 'admin', 'branch_id' => null]);
        $hr = $this->createUser(['role' => 'hr']);
        $emp = $this->createUser();
        $this->actingAs($hr);

        $this->post("/people/{$admin->id}/reset-password")->assertForbidden();
        $this->assertTrue(Hash::check('Password123!', $admin->fresh()->password));

        $this->post("/people/{$emp->id}", [
            'name' => $emp->name, 'email' => $emp->email, 'role' => 'admin', 'schedule_type' => 'shift',
            'branch_id' => $emp->branch_id, 'position_id' => $emp->position_id, 'hired_at' => '2026-01-01',
            'base_salary' => 5000000, 'active' => '1',
        ])->assertSessionHasErrors('role');
        $this->assertSame('employee', $emp->fresh()->role);
    }

    public function test_password_reset_uses_a_random_temporary_password_and_revokes_tokens(): void
    {
        $this->actingAsAdmin();
        $emp = $this->createUser();
        $emp->createToken('hp');

        $this->post("/people/{$emp->id}/reset-password")->assertSessionHas('temp_passwords');
        $emp->refresh();
        $this->assertFalse(Hash::check('12345678', $emp->password));
        $this->assertTrue((bool) $emp->must_change_password);
        $this->assertSame(0, $emp->tokens()->count());
    }

    public function test_api_token_is_limited_while_password_change_is_required(): void
    {
        $emp = $this->createUser(['must_change_password' => true]);
        $token = $emp->createToken('hp')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/attendance/history')
            ->assertForbidden()->assertJson(['password_change_required' => true]);
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_public_kiosk_qr_needs_the_branch_key(): void
    {
        $branch = $this->createBranch(['qr_secret' => 'rahasia-cabang']);

        $this->get('/kiosk/qr/' . $branch->code)->assertForbidden();
        $this->getJson('/kiosk/qr/code/' . $branch->code)->assertForbidden();
        $this->getJson('/kiosk/qr/code/' . $branch->code . '?k=' . $branch->kioskKey())->assertOk();
    }

    public function test_names_with_markup_are_rejected(): void
    {
        $emp = $this->createUser();
        $token = $emp->createToken('hp')->plainTextToken;

        $this->withToken($token)->patchJson('/api/v1/profile', ['name' => '<img src=x onerror=alert(1)>'])
            ->assertStatus(422);
    }

    public function test_manager_without_payroll_rights_does_not_see_salary(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id, 'base_salary' => 7654321, 'bank_account_number' => '1234567890']);
        $this->actingAsManager($branch);

        $this->get("/people/{$emp->id}")->assertOk()
            ->assertDontSee('7.654.321')->assertDontSee('1234567890')->assertSee('••••7890', false);
    }

    public function test_api_password_change_rotates_remember_token_and_revokes_other_tokens(): void
    {
        $emp = $this->createUser(['password' => Hash::make('Password123!')]);
        $emp->forceFill(['remember_token' => 'token-lama-remember-1234567890'])->saveQuietly();
        $currentToken = $emp->createToken('hp-aktif');
        $otherToken = $emp->createToken('hp-lama');

        $this->withToken($currentToken->plainTextToken)->postJson('/api/v1/auth/password', [
            'current_password' => 'Password123!',
            'new_password' => 'NewPassword456!',
            'new_password_confirmation' => 'NewPassword456!',
        ])->assertOk();

        $emp->refresh();
        $this->assertNotSame('token-lama-remember-1234567890', $emp->remember_token);
        $this->assertNotNull($emp->tokens()->find($currentToken->accessToken->id));
        $this->assertNull($emp->tokens()->find($otherToken->accessToken->id));
    }
}
