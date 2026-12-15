<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Services\AttendanceService;
use App\Services\PayrollCalculator;
use App\Support\AttendanceStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Koreksi massal, lupa absen pulang, notifikasi perangkat terkunci, label status.
 */
class AttendanceRecoveryToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_correction_turns_a_system_error_day_into_present(): void
    {
        $this->travelTo('2026-11-27 10:00:00');
        $admin = $this->actingAsAdmin();
        $branch = $this->createBranch();
        $a = $this->createUser(['branch_id' => $branch->id]);
        $b = $this->createUser(['branch_id' => $branch->id]);
        $c = $this->createUser(['branch_id' => $branch->id]);
        $sa = $this->createShift($a, $branch, ['start_at' => '2026-11-26 07:00:00', 'end_at' => '2026-11-26 15:00:00']);
        $sb = $this->createShift($b, $branch, ['start_at' => '2026-11-26 07:00:00', 'end_at' => '2026-11-26 15:00:00']);
        $sc = $this->createShift($c, $branch, ['start_at' => '2026-11-26 07:00:00', 'end_at' => '2026-11-26 15:00:00']);
        Attendance::create(['shift_id' => $sc->id, 'user_id' => $c->id, 'checkin_at' => '2026-11-26 06:58:00', 'checkout_at' => '2026-11-26 15:01:00', 'status' => 'present', 'late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 0]);
        DB::table('attendance_attempts')->insert(['user_id' => $a->id, 'shift_id' => $sa->id, 'action' => 'in', 'result' => 'rejected', 'reason' => 'Terlalu awal', 'evidence' => '{}', 'server_at' => '2026-11-26 06:51:00']);

        $page = $this->get("/attendance-bulk?branch_id={$branch->id}&date=2026-11-26");
        $page->assertOk()->assertSee('Terlalu awal')->assertSee('Tidak ada presensi');

        $this->assertSame(2, count(app(PayrollCalculator::class)->calculate($a->fresh(), '2026-12')['unpaid_dates']) + count(app(PayrollCalculator::class)->calculate($b->fresh(), '2026-12')['unpaid_dates']));

        $this->post('/attendance-bulk', [
            'branch_id' => $branch->id, 'date' => '2026-11-26', 'mode' => 'present',
            'reason' => 'Sistem error 26 Nov', 'shift_ids' => [$sa->id, $sb->id, $sc->id],
        ])->assertSessionHas('ok', '2 presensi dikoreksi.');

        $this->assertSame('corrected', Attendance::where('shift_id', $sa->id)->value('status'));
        $this->assertSame('present', Attendance::where('shift_id', $sc->id)->value('status'), 'presensi yang sudah hadir tidak disentuh');
        $this->assertSame([], app(PayrollCalculator::class)->calculate($a->fresh(), '2026-12')['unpaid_dates']);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'attendance', 'action' => 'bulk_correction', 'actor_id' => $admin->id]);
    }

    public function test_manager_of_another_branch_cannot_bulk_correct(): void
    {
        $this->travelTo('2026-11-27 10:00:00');
        $branch = $this->createBranch();
        $this->actingAsManager();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $s = $this->createShift($emp, $branch, ['start_at' => '2026-11-26 07:00:00', 'end_at' => '2026-11-26 15:00:00']);

        $this->post('/attendance-bulk', ['branch_id' => $branch->id, 'date' => '2026-11-26', 'mode' => 'present', 'reason' => 'coba coba', 'shift_ids' => [$s->id]])->assertForbidden();
    }

    public function test_missing_checkout_is_flagged_once_and_admin_notified(): void
    {
        $this->travelTo('2026-11-26 07:00:00');
        $branch = $this->createBranch();
        $emp = $this->createUser(['name' => 'Lupa Pulang', 'branch_id' => $branch->id]);
        $s = $this->createShift($emp, $branch, ['start_at' => '2026-11-26 07:00:00', 'end_at' => '2026-11-26 15:00:00']);
        Attendance::create(['shift_id' => $s->id, 'user_id' => $emp->id, 'checkin_at' => '2026-11-26 07:00:00', 'status' => 'present', 'late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 0]);

        $this->travelTo('2026-11-26 18:00:00');
        $this->artisan('hrd:lupa-absen-pulang')->expectsOutputToContain('0 presensi')->assertSuccessful();

        $this->travelTo('2026-11-26 23:00:00');
        $this->artisan('hrd:lupa-absen-pulang')->expectsOutputToContain('1 presensi')->assertSuccessful();
        $this->artisan('hrd:lupa-absen-pulang')->expectsOutputToContain('0 presensi')->assertSuccessful();
        $this->assertDatabaseHas('admin_notifications', ['type' => 'missing_checkout', 'subject_user_id' => $emp->id]);
        $this->assertNull(Attendance::first()->checkout_at);

        $this->actingAsAdmin();
        $this->get('/notifications')->assertOk()->assertSee('Lupa absen pulang: Lupa Pulang');
    }

    public function test_missing_checkout_can_auto_close_at_shift_end(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'missing_checkout_action'], ['value' => 'close_at_shift_end']);
        $this->travelTo('2026-11-26 07:00:00');
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $s = $this->createShift($emp, $branch, ['start_at' => '2026-11-26 07:00:00', 'end_at' => '2026-11-26 15:00:00']);
        Attendance::create(['shift_id' => $s->id, 'user_id' => $emp->id, 'checkin_at' => '2026-11-26 07:00:00', 'status' => 'present', 'late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 0]);

        $this->travelTo('2026-11-27 01:00:00');
        $this->artisan('hrd:lupa-absen-pulang')->assertSuccessful();
        $this->assertSame('2026-11-26 15:00:00', Attendance::first()->checkout_at->format('Y-m-d H:i:s'));
    }

    public function test_device_lock_rejection_notifies_admin_and_app_cannot_rebind_itself(): void
    {
        $branch = $this->createBranch(['latitude' => -6.175392, 'longitude' => 106.827153, 'radius_m' => 100]);
        $emp = $this->createUser(['name' => 'Nurhasanah', 'branch_id' => $branch->id, 'device_hash' => hash('sha256', 'hp_lama')]);
        $shift = $this->createShift($emp, $branch, [
            'start_at' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'end_at' => now('Asia/Jakarta')->addHours(8)->format('Y-m-d H:i:s'),
        ]);
        $this->actingAs($emp);
        session(['attendance_challenge' => 'c1']);
        $this->withCookie('hrd_device', 'hp_baru')->post("/attendance/{$shift->id}", [
            'action' => 'in', 'qr_code' => AttendanceService::qr($branch), 'latitude' => -6.175392, 'longitude' => 106.827153, 'accuracy' => 10, 'challenge' => 'c1',
        ])->assertSessionHasErrors('attendance');
        $this->assertDatabaseHas('admin_notifications', ['type' => 'device_locked', 'subject_user_id' => $emp->id]);

        Sanctum::actingAs($emp);
        $this->postJson('/api/v1/auth/device', ['device_hash' => 'hp_baru_lagi'])->assertStatus(409);
        $this->assertSame(hash('sha256', 'hp_lama'), $emp->fresh()->device_hash);
    }

    public function test_status_labels_no_longer_call_corrected_attendance_alfa(): void
    {
        $this->assertSame('Hadir (Dikoreksi)', AttendanceStatus::label('corrected'));
        $this->assertSame('Pulang Lebih Awal', AttendanceStatus::label('early_checkout'));
        $this->assertSame('Alfa', AttendanceStatus::label('absent'));
    }
}
