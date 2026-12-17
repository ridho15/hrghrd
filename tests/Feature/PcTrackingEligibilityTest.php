<?php

namespace Tests\Feature;

use App\Models\AttendanceException;
use App\Models\Brand;
use App\Models\Position;
use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PcTrackingEligibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.time_tracking.url' => 'https://tracker.example.test',
            'services.time_tracking.public_url' => 'https://tracking.hrgroup.id',
            'services.time_tracking.secret' => 'rahasia-uji',
        ]);
        Http::fake([
            'tracker.example.test/api/integration/hris/sync' => Http::response(['ok' => true, 'branches_synced' => 1, 'users_synced' => 1]),
            'tracker.example.test/api/integration/hris/attendance' => Http::response(['ok' => true]),
            'tracker.example.test/api/integration/hris/kpi*' => Http::response(['employees' => []]),
        ]);
    }

    private function checkinViaKioskQr(User $user, int $shiftId, string $qr)
    {
        $challenge = 'chal_' . uniqid();
        session(['attendance_challenge' => $challenge]);

        return $this->actingAs($user)
            ->withCookie('hrd_device', 'dev_123')
            ->post("/attendance/{$shiftId}", [
                'action' => 'in',
                'qr_code' => $qr,
                'latitude' => -6.175392,
                'longitude' => 106.827153,
                'accuracy' => 10,
                'challenge' => $challenge,
            ]);
    }

    public function test_non_pc_employee_checks_in_normally_without_notifying_shared_pc_tracker(): void
    {
        $branch = $this->createBranch(['code' => 'SUNRISE', 'latitude' => -6.175392, 'longitude' => 106.827153, 'radius_m' => 100]);
        $kasirPos = $this->createPosition(['name' => 'Kasir', 'uses_pc' => true]);
        $obPos = $this->createPosition(['name' => 'OB', 'uses_pc' => false]);

        $kasir = $this->createUser([
            'name' => 'Kasir Sunrise',
            'email' => 'kasir@sunrise.test',
            'branch_id' => $branch->id,
            'position_id' => $kasirPos->id,
            'device_hash' => hash('sha256', 'dev_123'),
        ]);
        $ob = $this->createUser([
            'name' => 'OB Sunrise',
            'email' => 'ob@sunrise.test',
            'branch_id' => $branch->id,
            'position_id' => $obPos->id,
            'device_hash' => hash('sha256', 'dev_123'),
        ]);

        $kasirShift = $this->createShift($kasir, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'end_at' => now('Asia/Jakarta')->addHours(8)->format('Y-m-d H:i:s'),
        ]);
        $obShift = $this->createShift($ob, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'end_at' => now('Asia/Jakarta')->addHours(8)->format('Y-m-d H:i:s'),
        ]);

        Http::fake(['tracker.example.test/*' => Http::response(['ok' => true])]);
        $qr = 'SUNRISE:' . AttendanceService::qr($branch) . ':DEV-PC01';

        // 1. Kasir check-in -> harus mengirim check_in ke Time Tracking
        $this->checkinViaKioskQr($kasir, $kasirShift->id, $qr)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', ['shift_id' => $kasirShift->id, 'user_id' => $kasir->id]);

        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/attendance')
            && ($body = json_decode($r->body(), true))
            && ($body['event'] ?? null) === 'check_in'
            && ($body['device_code'] ?? null) === 'PC01'
            && ($body['user']['id'] ?? null) === $kasir->id);

        // 2. OB check-in di QR PC bersama yang sama -> presensi berhasil, tapi TIDAK mengirim check_in PC
        $this->checkinViaKioskQr($ob, $obShift->id, $qr)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', ['shift_id' => $obShift->id, 'user_id' => $ob->id]);

        Http::assertNotSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/attendance')
            && ($body = json_decode($r->body(), true))
            && ($body['event'] ?? null) === 'check_in'
            && ($body['user']['id'] ?? null) === $ob->id);

        // 3. Jalur pengecualian masuk dan entri manual untuk OB juga tidak mengirim check_in PC
        $admin = $this->actingAsAdmin();
        $obShift2 = $this->createShift($ob, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->addDay()->format('Y-m-d 08:00:00'),
            'end_at' => now('Asia/Jakarta')->addDay()->format('Y-m-d 16:00:00'),
        ]);
        $ex = AttendanceException::create([
            'user_id' => $ob->id,
            'shift_id' => $obShift2->id,
            'action' => 'in',
            'claimed_time' => '08:00',
            'reason' => 'HP bermasalah',
            'status' => 'pending',
        ]);
        app(AttendanceService::class)->reviewException($ex, $admin, 'approved', 'OK');

        Http::assertNotSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/attendance')
            && ($body = json_decode($r->body(), true))
            && ($body['event'] ?? null) === 'check_in'
            && ($body['user']['id'] ?? null) === $ob->id);
    }

    public function test_per_user_override_takes_precedence_and_survives_device_reset(): void
    {
        $branch = $this->createBranch(['code' => 'SUNRISE']);
        $kasirPos = $this->createPosition(['name' => 'Kasir', 'uses_pc' => true]);
        $obPos = $this->createPosition(['name' => 'OB', 'uses_pc' => false]);

        $nonPcKasir = $this->createUser([
            'position_id' => $kasirPos->id,
            'branch_id' => $branch->id,
            'pc_tracking_override' => false,
        ]);
        $pcOb = $this->createUser([
            'position_id' => $obPos->id,
            'branch_id' => $branch->id,
            'pc_tracking_override' => true,
        ]);
        $normalOb = $this->createUser([
            'position_id' => $obPos->id,
            'branch_id' => $branch->id,
            'pc_tracking_override' => null,
        ]);

        $this->assertFalse($nonPcKasir->tracksPc());
        $this->assertTrue($pcOb->tracksPc());
        $this->assertFalse($normalOb->tracksPc());

        // Simulasi form "Reset Tautan Perangkat" pada people-show.blade.php (tanpa field pc_tracking_override)
        $this->actingAsAdmin();
        $this->post("/people/{$nonPcKasir->id}", [
            'name' => $nonPcKasir->name,
            'email' => $nonPcKasir->email,
            'role' => $nonPcKasir->role,
            'schedule_type' => 'shift',
            'branch_id' => $branch->id,
            'position_id' => $kasirPos->id,
            'hired_at' => '2026-01-01',
            'base_salary' => 5000000,
            'active' => 1,
            'reset_device' => 1,
        ])->assertSessionHasNoErrors();

        $nonPcKasir->refresh();
        $this->assertFalse($nonPcKasir->tracksPc());
        $this->assertSame(false, $nonPcKasir->pc_tracking_override);

        // Mengembalikan ke 'inherit'
        $this->post("/people/{$nonPcKasir->id}", [
            'name' => $nonPcKasir->name,
            'email' => $nonPcKasir->email,
            'role' => $nonPcKasir->role,
            'schedule_type' => 'shift',
            'branch_id' => $branch->id,
            'position_id' => $kasirPos->id,
            'pc_tracking_override' => 'inherit',
            'hired_at' => '2026-01-01',
            'base_salary' => 5000000,
            'active' => 1,
        ])->assertSessionHasNoErrors();

        $nonPcKasir->refresh();
        $this->assertNull($nonPcKasir->pc_tracking_override);
        $this->assertTrue($nonPcKasir->tracksPc());
    }

    public function test_position_crud_persists_uses_pc_audits_and_syncs_position_users(): void
    {
        $this->actingAsAdmin();

        $this->post('/positions', [
            'name' => 'Office Boy',
            'uses_pc' => '0',
        ])->assertRedirect();

        $pos = Position::where('name', 'Office Boy')->firstOrFail();
        $this->assertFalse($pos->uses_pc);

        $branch = $this->createBranch(['code' => 'SUNRISE']);
        $emp = $this->createUser(['name' => 'Andi OB', 'email' => 'andi.ob@sunrise.test', 'branch_id' => $branch->id, 'position_id' => $pos->id]);

        // Ubah ke uses_pc = 1 lalu kembali ke 0, pastikan syncPositionUsers mengirim status active sesuai tracksPc()
        Http::fake(['tracker.example.test/*' => Http::response(['ok' => true, 'branches_synced' => 0, 'users_synced' => 1])]);

        $this->post("/positions/{$pos->id}", [
            'name' => 'Office Boy',
            'uses_pc' => '1',
        ])->assertRedirect(route('positions.show', $pos->id));

        $this->assertTrue($pos->fresh()->uses_pc);
        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/sync')
            && ($u = collect(json_decode($r->body(), true)['users'] ?? [])->firstWhere('id', $emp->id))
            && $u['active'] === true);

        Http::fake(['tracker.example.test/*' => Http::response(['ok' => true, 'branches_synced' => 0, 'users_synced' => 1])]);
        $this->post("/positions/{$pos->id}", [
            'name' => 'Office Boy',
            'uses_pc' => '0',
        ])->assertRedirect(route('positions.show', $pos->id));

        $this->assertFalse($pos->fresh()->uses_pc);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'position', 'subject_id' => $pos->id, 'action' => 'update']);
        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/sync')
            && ($u = collect(json_decode($r->body(), true)['users'] ?? [])->firstWhere('id', $emp->id))
            && $u['active'] === false);
    }

    public function test_rbac_forbids_non_admin_from_changing_position_and_out_of_scope_user(): void
    {
        $pos = $this->createPosition(['name' => 'OB', 'uses_pc' => true]);

        $this->actingAsEmployee();
        $this->post("/positions/{$pos->id}", ['name' => 'OB', 'uses_pc' => '0'])->assertForbidden();
        $this->assertTrue($pos->fresh()->uses_pc);

        $this->actingAsManager();
        $this->post("/positions/{$pos->id}", ['name' => 'OB', 'uses_pc' => '0'])->assertForbidden();
        $this->assertTrue($pos->fresh()->uses_pc);

        $ddose = Brand::where('code', 'DDOSE')->firstOrFail();
        $limitless = Brand::where('code', 'LIMITLESS')->firstOrFail();
        $ddBranch = $this->createBranch(['brand_id' => $ddose->id]);
        $lfBranch = $this->createBranch(['brand_id' => $limitless->id]);
        $ddAdmin = $this->createUser(['role' => 'brand_admin', 'brand_id' => $ddose->id, 'branch_id' => null]);
        $lfEmp = $this->createUser(['branch_id' => $lfBranch->id, 'position_id' => $pos->id, 'pc_tracking_override' => null]);

        $this->actingAs($ddAdmin);
        $this->post("/people/{$lfEmp->id}", [
            'name' => $lfEmp->name,
            'email' => $lfEmp->email,
            'role' => 'employee',
            'branch_id' => $lfBranch->id,
            'position_id' => $pos->id,
            'pc_tracking_override' => '0',
            'hired_at' => '2026-01-01',
            'base_salary' => 4000000,
            'active' => 1,
        ])->assertForbidden();

        $this->assertNull($lfEmp->fresh()->pc_tracking_override);
        $this->assertNotNull($ddBranch->id);
    }

    public function test_non_pc_profile_and_kpi_display_friendly_status_and_block_token_regeneration(): void
    {
        $branch = $this->createBranch(['code' => 'SUNRISE']);
        $obPos = $this->createPosition(['name' => 'OB', 'uses_pc' => false]);
        $ob = $this->createUser(['name' => 'Budi OB', 'email' => 'budi.ob@sunrise.test', 'branch_id' => $branch->id, 'position_id' => $obPos->id]);

        $admin = $this->actingAsAdmin();

        $this->get("/people/{$ob->id}")
            ->assertOk()
            ->assertSee('Status Pelacakan Komputer: Non-PC')
            ->assertDontSee('Token Karyawan (PC Pribadi)');

        $this->from("/people/{$ob->id}")
            ->post("/people/{$ob->id}/tracker-token")
            ->assertRedirect("/people/{$ob->id}")
            ->assertSessionHasErrors('tracker');

        $this->get('/kpi')
            ->assertOk()
            ->assertSee('Budi OB')
            ->assertSee('Non-PC');

        $this->get("/kpi/{$ob->id}")
            ->assertOk()
            ->assertSee('Non-PC (Tanpa Komputer)');

        $this->assertNotNull($admin->id);
    }
}
