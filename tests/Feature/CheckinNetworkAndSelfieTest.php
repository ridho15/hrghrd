<?php

namespace Tests\Feature;

use App\Models\AttendanceSelfie;
use App\Services\AttendanceService;
use App\Services\SelfieGuard;
use App\Support\OfficeNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Check-in wajib WiFi kantor (IP publik kantor) dan selfie langsung dari kamera
 * dengan pemeriksaan manipulasi.
 */
class CheckinNetworkAndSelfieTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * JPEG berisi derau acak (mirip foto asli) atau warna polos (kamera ditutup).
     */
    private function jpeg(int $seed, bool $plain = false, int $w = 480, int $h = 640): string
    {
        mt_srand($seed);
        $img = imagecreatetruecolor($w, $h);
        if ($plain) {
            imagefill($img, 0, 0, imagecolorallocate($img, 120, 120, 120));
        } else {
            for ($y = 0; $y < $h; $y += 8) {
                for ($x = 0; $x < $w; $x += 8) {
                    imagefilledrectangle($img, $x, $y, $x + 7, $y + 7, imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
                }
            }
        }
        ob_start();
        imagejpeg($img, null, 85);

        return (string) ob_get_clean();
    }

    private function dataUrl(string $jpeg): string
    {
        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }

    /**
     * @return array{0: \App\Models\Branch, 1: \App\Models\User, 2: \App\Models\Shift}
     */
    private function setupShift(array $branchAttrs = []): array
    {
        $branch = $this->createBranch($branchAttrs + ['latitude' => -6.175392, 'longitude' => 106.827153, 'radius_m' => 100]);
        $emp = $this->createUser(['name' => 'Yusuf', 'branch_id' => $branch->id, 'device_hash' => hash('sha256', 'dev_1')]);
        $shift = $this->createShift($emp, $branch, [
            'start_at' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'end_at' => now('Asia/Jakarta')->addHours(8)->format('Y-m-d H:i:s'),
        ]);

        return [$branch, $emp, $shift];
    }

    private function checkin($branch, $shift, array $extra = [], string $ip = '127.0.0.1')
    {
        session(['attendance_challenge' => 'c1']);

        return $this->withCookie('hrd_device', 'dev_1')->withServerVariables(['REMOTE_ADDR' => $ip])->post("/attendance/{$shift->id}", $extra + [
            'action' => 'in', 'qr_code' => AttendanceService::qr($branch), 'latitude' => -6.175392, 'longitude' => 106.827153, 'accuracy' => 10, 'challenge' => 'c1',
        ]);
    }

    public function test_office_network_matching_supports_ips_and_cidr(): void
    {
        $b = (object) ['network_required' => true, 'network_ips' => "103.20.30.40, 36.80.0.0/16\n2001:db8::/32"];
        $this->assertTrue(OfficeNetwork::allows($b, '103.20.30.40'));
        $this->assertTrue(OfficeNetwork::allows($b, '36.80.12.7'));
        $this->assertTrue(OfficeNetwork::allows($b, '2001:db8::5'));
        $this->assertFalse(OfficeNetwork::allows($b, '114.124.1.1'));
        $this->assertTrue(OfficeNetwork::allows((object) ['network_required' => true, 'network_ips' => ''], '1.2.3.4'), 'kosong = tidak mengunci');
        $this->assertTrue(OfficeNetwork::allows((object) ['network_required' => false, 'network_ips' => '1.1.1.1'], '9.9.9.9'));
        $this->assertFalse(OfficeNetwork::isValidEntry('300.1.1.1'));
    }

    public function test_checkin_outside_office_wifi_is_rejected(): void
    {
        [$branch, $emp, $shift] = $this->setupShift(['network_required' => true, 'network_ips' => '103.20.30.40']);
        $this->actingAs($emp);

        $this->checkin($branch, $shift, [], '114.124.1.1')->assertSessionHasErrors('attendance');
        $this->assertDatabaseMissing('attendances', ['shift_id' => $shift->id]);
        $this->assertDatabaseHas('attendance_attempts', ['shift_id' => $shift->id, 'result' => 'rejected', 'reason' => 'Tidak tersambung ke WiFi kantor. Sambungkan HP ke WiFi kantor cabang lalu coba lagi. Ajukan pengecualian jika perlu.']);

        $this->checkin($branch, $shift, [], '103.20.30.40')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', ['shift_id' => $shift->id]);
    }

    public function test_selfie_required_rejects_missing_and_accepts_live_photo(): void
    {
        [$branch, $emp, $shift] = $this->setupShift(['checkin_selfie_required' => true]);
        $this->actingAs($emp);

        $this->checkin($branch, $shift)->assertSessionHasErrors('attendance');
        $this->assertDatabaseMissing('attendances', ['shift_id' => $shift->id]);

        $this->checkin($branch, $shift, ['selfie' => $this->dataUrl($this->jpeg(1)), 'selfie_captured_at' => (string) now()->getTimestampMs()])->assertSessionHasNoErrors();
        $selfie = AttendanceSelfie::firstOrFail();
        $this->assertSame('ok', $selfie->status);
        $this->assertSame([], $selfie->flags);
        Storage::disk('local')->assertExists($selfie->path);
    }

    public function test_reused_photo_is_rejected_and_similar_photo_is_flagged(): void
    {
        [$branch, $emp, $shift] = $this->setupShift(['checkin_selfie_required' => true]);
        $photo = $this->jpeg(7);
        AttendanceSelfie::create(['user_id' => $emp->id, 'branch_id' => $branch->id, 'path' => 'x.jpg', 'sha256' => hash('sha256', $photo),
            'phash' => app(SelfieGuard::class)->analyze($photo, 999)['phash'], 'status' => 'ok']);
        $this->actingAs($emp);

        // Persis sama: ditolak.
        $this->checkin($branch, $shift, ['selfie' => $this->dataUrl($photo)])->assertSessionHasErrors('attendance');
        $this->assertDatabaseMissing('attendances', ['shift_id' => $shift->id]);

        // Foto yang sama dikompres ulang (misal difoto dari layar lalu dikirim): lolos tapi ditandai.
        $img = imagecreatefromstring($photo);
        ob_start();
        imagejpeg($img, null, 60);
        $recompressed = (string) ob_get_clean();
        $this->checkin($branch, $shift, ['selfie' => $this->dataUrl($recompressed)])->assertSessionHasNoErrors();
        $latest = AttendanceSelfie::latest('id')->firstOrFail();
        $this->assertSame('suspect', $latest->status);
        $this->assertContains('near_duplicate', $latest->flags);
        $this->assertDatabaseHas('admin_notifications', ['type' => 'selfie_suspect', 'subject_user_id' => $emp->id]);
    }

    public function test_covered_camera_and_wrong_clock_are_flagged(): void
    {
        $guard = app(SelfieGuard::class);
        $this->assertContains('uniform_image', $guard->analyze($this->jpeg(1, true), 1)['flags']);
        $this->assertContains('clock_skew', $guard->analyze($this->jpeg(2), 1, (string) (now()->getTimestampMs() - 600000))['flags']);
        $this->assertNotNull($guard->analyze('bukan gambar sama sekali, hanya teks yang cukup panjang untuk lolos batas ukuran minimal ' . str_repeat('x', 3000), 1)['reject']);
    }

    public function test_mobile_api_can_send_selfie_as_base64(): void
    {
        [$branch, $emp, $shift] = $this->setupShift(['checkin_selfie_required' => true]);
        Sanctum::actingAs($emp);

        $this->postJson('/api/v1/attendance/checkin', [
            'shift_id' => $shift->id, 'qr_code' => AttendanceService::qr($branch), 'latitude' => -6.175392, 'longitude' => 106.827153,
            'accuracy' => 10, 'device_token' => 'dev_1', 'selfie' => base64_encode($this->jpeg(3)),
        ])->assertSuccessful();
        $this->assertSame(1, AttendanceSelfie::count());
    }

    public function test_selfie_review_page_and_permissions(): void
    {
        [$branch, $emp, $shift] = $this->setupShift(['checkin_selfie_required' => true]);
        $this->actingAs($emp);
        $this->checkin($branch, $shift, ['selfie' => $this->dataUrl($this->jpeg(1, true))]);
        $selfie = AttendanceSelfie::firstOrFail();
        $this->assertSame('suspect', $selfie->status);

        $this->get("/attendance-selfies/{$selfie->id}/image")->assertOk(); // pemilik
        $other = $this->createUser(['branch_id' => $this->createBranch()->id]);
        $this->actingAs($other)->get("/attendance-selfies/{$selfie->id}/image")->assertForbidden();
        $this->actingAs($other)->get('/attendance-selfies')->assertForbidden();

        $manager = $this->createUser(['role' => 'manager', 'branch_id' => $branch->id]);
        $this->actingAs($manager)->get('/attendance-selfies')->assertOk()->assertSee('Yusuf')->assertSee('Gambar hampir polos');
        $this->actingAs($manager)->post("/attendance-selfies/{$selfie->id}/review", ['decision' => 'ok'])->assertRedirect();
        $this->assertSame('reviewed_ok', $selfie->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'attendance_selfie', 'action' => 'review_ok']);
    }

    public function test_checkin_page_shows_camera_block_only_when_required(): void
    {
        [$branch, $emp, $shift] = $this->setupShift(['checkin_selfie_required' => true]);
        $this->actingAs($emp)->get('/attendance/today')->assertOk()->assertSee('Selfie check-in (wajib)')->assertDontSee('type="file" name="selfie"', false);
        $branch->update(['checkin_selfie_required' => false]);
        $this->get('/attendance/today')->assertOk()->assertDontSee('Selfie check-in (wajib)');
    }

    public function test_branch_form_saves_network_and_selfie_settings(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $base = ['name' => $branch->name, 'latitude' => -6.17, 'longitude' => 106.82, 'radius_m' => 100];
        $this->get("/branches/{$branch->id}/edit")->assertOk()->assertSee('IP Anda saat ini');

        $this->from("/branches/{$branch->id}/edit")->post("/branches/{$branch->id}", $base + ['network_required' => 1, 'network_ips' => ''])->assertSessionHasErrors('network_ips');
        $this->from("/branches/{$branch->id}/edit")->post("/branches/{$branch->id}", $base + ['network_required' => 1, 'network_ips' => '999.1.1.1'])->assertSessionHasErrors('network_ips');
        $this->post("/branches/{$branch->id}", $base + ['network_required' => 1, 'network_ips' => '103.20.30.40', 'checkin_selfie_required' => 1])->assertSessionHasNoErrors();

        $branch->refresh();
        $this->assertTrue($branch->network_required);
        $this->assertTrue($branch->checkin_selfie_required);
        $this->assertSame('103.20.30.40', $branch->network_ips);
    }
}
