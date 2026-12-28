<?php

namespace Tests\Feature;

use App\Services\AttendanceService;
use App\Services\TimeTrackingNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Komputer bersama: absen masuk lewat QR yang tampil di komputer kantor
 * memberi tahu Time Tracking siapa yang memakai komputer itu.
 */
class TimeTrackingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.time_tracking.url' => 'https://tracker.example.test',
            'services.time_tracking.secret' => 'rahasia-uji',
        ]);
        Http::fake(['tracker.example.test/*' => Http::response(['ok' => true])]);
    }

    /**
     * @return array{0: \App\Models\Branch, 1: \App\Models\User, 2: \App\Models\Shift}
     */
    private function employeeWithShift(): array
    {
        $branch = $this->createBranch(['code' => 'JKT01', 'latitude' => -6.175392, 'longitude' => 106.827153, 'radius_m' => 100]);
        $employee = $this->createUser([
            'name' => 'Vanessa',
            'email' => 'vanessa@hrg.test',
            'branch_id' => $branch->id,
            'device_hash' => hash('sha256', 'dev_123'),
        ]);
        $shift = $this->createShift($employee, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'end_at' => now('Asia/Jakarta')->addHours(8)->format('Y-m-d H:i:s'),
        ]);

        return [$branch, $employee, $shift];
    }

    private function act(int $shiftId, string $action, string $qr)
    {
        $challenge = 'chal_' . uniqid();
        session(['attendance_challenge' => $challenge]);

        return $this->withCookie('hrd_device', 'dev_123')->post("/attendance/{$shiftId}", [
            'action' => $action,
            'qr_code' => $qr,
            'latitude' => -6.175392,
            'longitude' => 106.827153,
            'accuracy' => 10,
            'challenge' => $challenge,
        ]);
    }

    public function test_kiosk_with_device_shows_notice_and_puts_the_computer_code_in_the_qr(): void
    {
        $branch = $this->createBranch(['code' => 'JKT01']);

        $k = $branch->kioskKey();
        // Tanpa kunci kiosk, halaman dan kode QR tidak bisa dibuka orang yang tidak login.
        $this->get('/kiosk/qr/JKT01')->assertForbidden();
        $this->getJson('/kiosk/qr/code/JKT01')->assertForbidden();
        $this->getJson('/kiosk/qr/code/JKT01?k=salah')->assertForbidden();

        $page = $this->get("/kiosk/qr/JKT01?device=abcd2345&k={$k}");
        $page->assertOk();
        $page->assertSee('Komputer ini memakai HRG Tracker (kode ABCD2345)');
        $page->assertSee('device=ABCD2345', false);

        $code = AttendanceService::qr($branch, intdiv(now()->timestamp, AttendanceService::QR_INTERVAL_SECONDS));
        $this->getJson("/kiosk/qr/code/JKT01?device=ABCD2345&k={$k}")
            ->assertOk()
            ->assertJsonPath('qr_payload', "JKT01:{$code}:DEV-ABCD2345")
            ->assertJsonPath('code', $code);

        $this->getJson("/kiosk/qr/code/JKT01?device=bad!code&k={$k}")->assertJsonPath('qr_payload', $code);
        $this->get("/kiosk/qr/JKT01?k={$k}")->assertDontSee('memakai HRG Tracker');
    }

    public function test_device_code_is_read_only_from_the_third_qr_part(): void
    {
        $this->assertSame('ABCD2345', TimeTrackingNotifier::deviceFromQr('jkt01:12345678:dev-abcd2345'));
        $this->assertNull(TimeTrackingNotifier::deviceFromQr('JKT01:12345678'));
        $this->assertNull(TimeTrackingNotifier::deviceFromQr('12345678'));
        $this->assertNull(TimeTrackingNotifier::deviceFromQr('JKT01:12345678:ABCD2345'));
        $this->assertNull(TimeTrackingNotifier::deviceFromQr('JKT01:12345678:DEV-AB'));
    }

    public function test_check_in_by_scanning_a_shared_computer_qr_notifies_the_tracker_with_a_valid_signature(): void
    {
        [$branch, $employee, $shift] = $this->employeeWithShift();
        $this->actingAs($employee);
        $code = AttendanceService::qr($branch);

        $this->act($shift->id, 'in', "JKT01:{$code}:DEV-ABCD2345")->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', ['shift_id' => $shift->id]);

        Http::assertSent(function (ClientRequest $request) use ($employee): bool {
            $body = json_decode($request->body(), true);
            $expected = hash_hmac('sha256', $request->header('X-HRG-Timestamp')[0] . "\nPOST\n/api/integration/hris/attendance\n" . hash('sha256', $request->body()), 'rahasia-uji');

            return $request->url() === 'https://tracker.example.test/api/integration/hris/attendance'
                && hash_equals($expected, $request->header('X-HRG-Signature')[0])
                && $body['event'] === 'check_in'
                && $body['device_code'] === 'ABCD2345'
                && $body['user']['id'] === $employee->id
                && $body['user']['email'] === 'vanessa@hrg.test';
        });
    }

    public function test_check_in_with_a_plain_branch_code_falls_back_to_branch_default_device(): void
    {
        [$branch, $employee, $shift] = $this->employeeWithShift();
        $this->actingAs($employee);

        $this->act($shift->id, 'in', AttendanceService::qr($branch))->assertSessionHasNoErrors();
        Http::assertSent(function (ClientRequest $r) use ($employee): bool {
            $body = json_decode($r->body(), true);

            return str_contains($r->url(), '/api/integration/hris/attendance')
                && ($body['event'] ?? null) === 'check_in'
                && ($body['device_code'] ?? null) === null
                && ($body['branch_code'] ?? null) === 'JKT01'
                && ($body['user']['id'] ?? null) === $employee->id;
        });

        $this->travel(2)->hours();
        $this->act($shift->id, 'out', AttendanceService::qr($branch))->assertSessionHasNoErrors();
        Http::assertSent(fn (ClientRequest $r): bool => (json_decode($r->body(), true)['event'] ?? null) === 'check_out');
    }

    public function test_rejected_check_in_does_not_notify(): void
    {
        [, $employee, $shift] = $this->employeeWithShift();
        $this->actingAs($employee);

        $this->act($shift->id, 'in', 'JKT01:00000000:DEV-ABCD2345')->assertSessionHasErrors('attendance');
        Http::assertNotSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/attendance'));
    }

    public function test_tracker_outage_never_blocks_attendance(): void
    {
        Http::fake(['tracker.example.test/*' => Http::response('down', 503)]);
        [$branch, $employee, $shift] = $this->employeeWithShift();
        $this->actingAs($employee);

        $this->act($shift->id, 'in', 'JKT01:' . AttendanceService::qr($branch) . ':DEV-ABCD2345')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', ['shift_id' => $shift->id]);
    }

    public function test_nothing_is_sent_when_the_integration_is_not_configured(): void
    {
        config(['services.time_tracking.url' => null]);
        [$branch, $employee, $shift] = $this->employeeWithShift();
        $this->actingAs($employee);

        $this->act($shift->id, 'in', 'JKT01:' . AttendanceService::qr($branch) . ':DEV-ABCD2345')->assertSessionHasNoErrors();
        Http::assertNothingSent();
    }

    public function test_approved_checkout_exception_notifies_time_tracking(): void
    {
        [$branch, $employee, $shift] = $this->employeeWithShift();
        $admin = $this->actingAsAdmin();

        \App\Models\Attendance::create([
            'shift_id' => $shift->id,
            'user_id' => $employee->id,
            'checkin_at' => now('Asia/Jakarta')->subHours(4)->format('Y-m-d H:i:s'),
            'status' => 'present',
            'late_minutes' => 0,
            'late_units' => 0,
            'overtime_minutes' => 0,
        ]);

        $ex = \App\Models\AttendanceException::create([
            'user_id' => $employee->id,
            'shift_id' => $shift->id,
            'action' => 'out',
            'claimed_time' => now('Asia/Jakarta')->format('H:i'),
            'reason' => 'Lupa scan saat pulang',
            'status' => 'pending',
        ]);

        app(AttendanceService::class)->reviewException($ex, $admin, 'approved', 'Disetujui');

        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/attendance')
            && ($data = json_decode($r->body(), true))
            && ($data['event'] ?? null) === 'check_out'
            && ($data['user']['id'] ?? null) === $employee->id);
    }

    public function test_missing_checkout_command_notifies_time_tracking(): void
    {
        $branch = $this->createBranch(['code' => 'JKT01']);
        $employee = $this->createUser(['email' => 'lupa@hrg.test', 'branch_id' => $branch->id]);
        $shift = $this->createShift($employee, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->subHours(20)->format('Y-m-d H:i:s'),
            'end_at' => now('Asia/Jakarta')->subHours(12)->format('Y-m-d H:i:s'),
        ]);
        \App\Models\Attendance::create([
            'shift_id' => $shift->id,
            'user_id' => $employee->id,
            'checkin_at' => now('Asia/Jakarta')->subHours(20)->format('Y-m-d H:i:s'),
            'status' => 'present',
            'late_minutes' => 0,
            'late_units' => 0,
            'overtime_minutes' => 0,
        ]);

        $this->artisan('hrd:lupa-absen-pulang')->assertExitCode(0);

        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/attendance')
            && ($data = json_decode($r->body(), true))
            && ($data['event'] ?? null) === 'check_out'
            && ($data['user']['id'] ?? null) === $employee->id);
    }

    public function test_manual_attendance_checkout_and_correction_notify_time_tracking(): void
    {
        $branch = $this->createBranch(['code' => 'JKT01']);
        $employee = $this->createUser(['email' => 'manual@hrg.test', 'branch_id' => $branch->id]);
        $admin = $this->actingAsAdmin();

        $shift1 = $this->createShift($employee, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->subHours(5)->format('Y-m-d H:i:s'),
            'end_at' => now('Asia/Jakarta')->addHours(3)->format('Y-m-d H:i:s'),
        ]);

        $service = app(AttendanceService::class);
        $service->createManual($shift1, [
            'status' => 'present',
            'checkin_at' => now('Asia/Jakarta')->subHours(5)->format('Y-m-d H:i:s'),
            'checkout_at' => now('Asia/Jakarta')->subMinutes(10)->format('Y-m-d H:i:s'),
            'reason' => 'Input manual oleh admin',
        ], $admin);

        $attendanceCount = fn (): int => collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/api/integration/hris/attendance'))
            ->count();
        $this->assertSame(1, $attendanceCount());

        // Koreksi historis > 6 hari lalu tidak boleh menutup sesi hari ini
        $oldShift = $this->createShift($employee, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->subDays(10)->format('Y-m-d 08:00:00'),
            'end_at' => now('Asia/Jakarta')->subDays(10)->format('Y-m-d 16:00:00'),
        ]);
        $oldAtt = \App\Models\Attendance::create([
            'shift_id' => $oldShift->id,
            'user_id' => $employee->id,
            'checkin_at' => now('Asia/Jakarta')->subDays(10)->format('Y-m-d 08:00:00'),
            'status' => 'present',
            'late_minutes' => 0,
            'late_units' => 0,
            'overtime_minutes' => 0,
        ]);

        $service->correct($oldAtt, [
            'status' => 'corrected',
            'checkout_at' => now('Asia/Jakarta')->subDays(10)->format('Y-m-d 16:00:00'),
            'reason' => 'Koreksi masa lalu',
        ]);

        $this->assertSame(1, $attendanceCount());
    }

    public function test_open_checkin_exception_and_manual_open_checkin_notify_time_tracking(): void
    {
        $branch = $this->createBranch(['code' => 'SUNRISE']);
        $emp1 = $this->createUser(['email' => 'siang1@sunrise.test', 'branch_id' => $branch->id]);
        $emp2 = $this->createUser(['email' => 'siang2@sunrise.test', 'branch_id' => $branch->id]);
        $admin = $this->actingAsAdmin();

        $shift1 = $this->createShift($emp1, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->subHour()->format('Y-m-d H:i:s'),
            'end_at' => now('Asia/Jakarta')->addHours(7)->format('Y-m-d H:i:s'),
        ]);
        $ex = \App\Models\AttendanceException::create([
            'user_id' => $emp1->id,
            'shift_id' => $shift1->id,
            'action' => 'in',
            'claimed_time' => now('Asia/Jakarta')->subMinutes(30)->format('H:i'),
            'reason' => 'Kamera HP bermasalah saat masuk shift siang',
            'status' => 'pending',
        ]);

        $service = app(AttendanceService::class);
        $service->reviewException($ex, $admin, 'approved', 'Disetujui');

        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/attendance')
            && ($data = json_decode($r->body(), true))
            && ($data['event'] ?? null) === 'check_in'
            && ($data['branch_code'] ?? null) === 'SUNRISE'
            && ($data['user']['id'] ?? null) === $emp1->id);

        $shift2 = $this->createShift($emp2, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->subMinutes(20)->format('Y-m-d H:i:s'),
            'end_at' => now('Asia/Jakarta')->addHours(8)->format('Y-m-d H:i:s'),
        ]);
        $service->createManual($shift2, [
            'status' => 'present',
            'checkin_at' => now('Asia/Jakarta')->subMinutes(15)->format('Y-m-d H:i:s'),
            'reason' => 'Check-in manual shift berjalan',
        ], $admin);

        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/integration/hris/attendance')
            && ($data = json_decode($r->body(), true))
            && ($data['event'] ?? null) === 'check_in'
            && ($data['branch_code'] ?? null) === 'SUNRISE'
            && ($data['user']['id'] ?? null) === $emp2->id);

        // Kontrol negatif: entri manual historis (> 6 hari lalu) tidak boleh mengirim notifikasi check_in
        $oldShift = $this->createShift($emp2, $branch, [
            'status' => 'approved',
            'start_at' => now('Asia/Jakarta')->subDays(8)->format('Y-m-d 13:00:00'),
            'end_at' => now('Asia/Jakarta')->subDays(8)->format('Y-m-d 21:00:00'),
        ]);
        $beforeCount = count(Http::recorded());
        $service->createManual($oldShift, [
            'status' => 'present',
            'checkin_at' => now('Asia/Jakarta')->subDays(8)->format('Y-m-d 13:00:00'),
            'reason' => 'Rekap historis',
        ], $admin);
        $this->assertSame($beforeCount, count(Http::recorded()));
    }

    public function test_transient_tracker_failure_retries_and_succeeds(): void
    {
        Http::fake([
            'tracker.example.test/*' => Http::sequence()
                ->push('temporary error', 503)
                ->push(['ok' => true], 200),
        ]);

        [$branch, $employee, $shift] = $this->employeeWithShift();
        $this->actingAs($employee);

        $this->act($shift->id, 'in', 'JKT01:' . AttendanceService::qr($branch) . ':DEV-ABCD2345')->assertSessionHasNoErrors();
        $this->assertSame(2, count(Http::recorded()));
    }
}
