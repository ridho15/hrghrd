<?php

namespace Tests\Feature;

use App\Models\StoreCheck;
use App\Services\StoreCheck\StoreCheckAi;
use App\Services\StoreCheck\StoreCheckService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Laporan buka/tutup tempat usaha: tugas shift pertama/terakhir, AI Gemini, anomali, Lorium,
 * penahanan absen pulang, eskalasi, hapus video lama, dan pengaruh ke KPI.
 */
class StoreCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-09-15 21:30:00', 'Asia/Jakarta'));
        config(['services.gemini.key' => 'kunci-uji', 'services.lorium.webhook_url' => 'https://lorium.test/hook', 'services.lorium.secret' => 'rahasia-lorium']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function photo(): string
    {
        $img = imagecreatetruecolor(320, 240);
        for ($i = 0; $i < 400; $i++) {
            imagesetpixel($img, random_int(0, 319), random_int(0, 239), imagecolorallocate($img, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        ob_start();
        imagejpeg($img, null, 90);

        return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
    }

    private function video(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('video.webm', str_repeat("\x1A\x45\xDF\xA3", 4000));
    }

    /** @return array{0: \App\Models\Branch, 1: \App\Models\User, 2: \App\Models\User, 3: \App\Models\Shift, 4: \App\Models\Shift} */
    private function storeWithTwoShifts(): array
    {
        $branch = $this->createBranch(['store_check_enabled' => true, 'store_check_blocks_checkout' => true]);
        $branch->forceFill(['store_check_enabled_at' => Carbon::parse('2026-09-01 00:00:00')])->saveQuietly();
        $morning = $this->createUser(['branch_id' => $branch->id]);
        $night = $this->createUser(['branch_id' => $branch->id]);
        $open = $this->createShift($morning, $branch, ['start_at' => '2026-09-15 08:00:00', 'end_at' => '2026-09-15 16:00:00']);
        $close = $this->createShift($night, $branch, ['start_at' => '2026-09-15 14:00:00', 'end_at' => '2026-09-15 22:00:00']);

        return [$branch, $morning, $night, $open, $close];
    }

    /** Jawaban Gemini berikutnya (bisa diganti di tengah test; Http::fake hanya didaftarkan sekali). */
    private array $aiReply = [];

    private bool $faked = false;

    private function fakeGemini(string $status, float $confidence = 0.9, string $reason = 'Gembok terpasang rapat.'): void
    {
        $this->aiReply = ['status' => $status, 'confidence' => $confidence, 'reason' => $reason];
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake([
            'generativelanguage.googleapis.com/*' => fn () => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($this->aiReply)]]]]]]),
            'lorium.test/*' => Http::response(['ok' => true]),
        ]);
    }

    public function test_first_shift_opens_and_last_shift_closes(): void
    {
        [, $morning, $night, $open, $close] = $this->storeWithTwoShifts();
        $service = app(StoreCheckService::class);

        $this->assertSame($open->id, $service->dutyFor($morning, '2026-09-15')['open']?->id);
        $this->assertNull($service->dutyFor($morning, '2026-09-15')['close']);
        $this->assertSame($close->id, $service->dutyFor($night, '2026-09-15')['close']?->id);
        $this->assertNull($service->dutyFor($night, '2026-09-15')['open']);
    }

    public function test_checkout_of_last_shift_waits_for_close_report_and_ai_ok_keeps_it_clean(): void
    {
        [, , $night, , $close] = $this->storeWithTwoShifts();
        $service = app(StoreCheckService::class);
        $this->assertTrue($service->blocksCheckout($close));

        $this->fakeGemini('ok');
        $this->actingAs($night)->post('/buka-tutup/close', [
            'shift_id' => $close->id, 'photo_lock' => $this->photo(), 'photo_process' => $this->photo(), 'video' => $this->video(),
        ])->assertRedirect('/buka-tutup')->assertSessionHasNoErrors();

        $check = StoreCheck::firstOrFail();
        $this->assertFalse($service->blocksCheckout($close));
        $service->process($check->id); // di produksi berjalan setelah respons dikirim
        $check->refresh();
        $this->assertSame('ok', $check->ai_status);
        $this->assertSame('none', $check->anomaly_status);
        Storage::disk('local')->assertExists($check->photo_lock_path);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'lorium.test'));
    }

    public function test_non_duty_employee_cannot_send_close_report(): void
    {
        [, $morning, , $open] = $this->storeWithTwoShifts();
        $this->actingAs($morning)->post('/buka-tutup/close', [
            'shift_id' => $open->id, 'photo_lock' => $this->photo(), 'photo_process' => $this->photo(), 'video' => $this->video(),
        ])->assertSessionHasErrors('store_check');
        $this->assertSame(0, StoreCheck::count());
    }

    public function test_ai_anomaly_notifies_lorium_and_proof_from_group_resolves_it(): void
    {
        [$branch, , $night, , $close] = $this->storeWithTwoShifts();
        $this->fakeGemini('anomaly', 0.8, 'Gembok hanya digantung, belum terkunci.');
        $this->actingAs($night)->post('/buka-tutup/close', [
            'shift_id' => $close->id, 'photo_lock' => $this->photo(), 'photo_process' => $this->photo(), 'video' => $this->video(),
        ]);
        $check = StoreCheck::firstOrFail();
        app(StoreCheckService::class)->process($check->id);
        $check->refresh();
        $this->assertSame('open', $check->anomaly_status);
        $this->assertNotNull($check->proof_deadline_at);
        Http::assertSent(function ($r) use ($check) {
            return str_contains($r->url(), 'lorium.test')
                && $r->header('X-HRG-Event')[0] === 'store_check.anomaly'
                && $r['store_check']['id'] === $check->id
                && $r->hasHeader('X-HRG-Signature');
        });

        // Lorium meneruskan foto bukti dari grup.
        $this->fakeGemini('ok', 0.95, 'Gembok terkunci rapat.');
        $body = json_encode(['photo' => $this->photo(), 'sent_by' => 'Fikri']);
        $path = "/api/v1/integrations/lorium/store-checks/{$check->id}/proof";
        $ts = (string) time();
        $sig = hash_hmac('sha256', $ts . "\nPOST\n" . $path . "\n" . hash('sha256', $body), 'rahasia-lorium');

        $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)->assertUnauthorized();
        $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HRG_TIMESTAMP' => $ts, 'HTTP_X_HRG_SIGNATURE' => $sig,
        ], $body)->assertOk()->assertJson(['anomaly_status' => 'resolved']);

        $check->refresh();
        $this->assertSame('lorium', $check->proof_source);
        $this->assertSame('resolved', $check->anomaly_status);
        $this->assertSame($branch->id, $check->branch_id);
    }

    public function test_missing_report_and_unanswered_anomaly_escalate_and_cut_kpi(): void
    {
        [$branch, $morning, $night] = $this->storeWithTwoShifts();
        Http::fake(['lorium.test/*' => Http::response(['ok' => true])]);
        $service = app(StoreCheckService::class);

        // 23.10: tutup (22.00) lewat 60 menit, buka (08.00) juga belum dilaporkan.
        $stats = $service->scan(Carbon::parse('2026-09-15 23:10:00', 'Asia/Jakarta'));
        $this->assertSame(2, $stats['missing']);
        $close = StoreCheck::where('type', 'close')->firstOrFail();
        $this->assertSame('missing', $close->ai_status);
        $this->assertSame('open', $close->anomaly_status);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'lorium.test') && $r->header('X-HRG-Event')[0] === 'store_check.missing');

        // Bukti tidak dikirim sampai batas waktu: eskalasi.
        Carbon::setTestNow(now()->addMinutes(31));
        $stats = $service->scan(Carbon::parse('2026-09-15 23:45:00', 'Asia/Jakarta'));
        $this->assertSame(2, $stats['escalated']);
        $this->assertSame('escalated', $close->fresh()->anomaly_status);

        $counts = $service->escalationsByUser(null, '2026-09-01', '2026-09-30');
        $this->assertSame(1, $counts[$night->id] ?? 0);
        $this->assertSame(1, $counts[$morning->id] ?? 0);
        $this->assertSame($branch->id, $close->branch_id);
    }

    public function test_shifts_before_the_feature_was_enabled_are_not_reported_missing(): void
    {
        [$branch] = $this->storeWithTwoShifts();
        $branch->update(['store_check_enabled' => false]);
        $branch->update(['store_check_enabled' => true]); // dinyalakan 21.30, setelah shift mulai
        Http::fake(['lorium.test/*' => Http::response(['ok' => true])]);

        $stats = app(StoreCheckService::class)->scan(Carbon::parse('2026-09-15 23:10:00', 'Asia/Jakarta'));
        $this->assertSame(0, $stats['missing']);
        Http::assertNothingSent();
    }

    public function test_videos_are_deleted_after_retention_and_media_is_private(): void
    {
        [$branch, , $night] = $this->storeWithTwoShifts();
        Storage::disk('local')->put('store-checks/x/video.webm', 'video');
        Storage::disk('local')->put('store-checks/x/lock.jpg', 'foto');
        $check = StoreCheck::create([
            'branch_id' => $branch->id, 'business_date' => '2026-08-01', 'type' => 'close', 'user_id' => $night->id,
            'photo_lock_path' => 'store-checks/x/lock.jpg', 'video_path' => 'store-checks/x/video.webm',
            'submitted_at' => now()->subDays(41), 'ai_status' => 'ok',
        ]);

        $other = $this->createUser();
        $this->actingAs($other)->get("/buka-tutup/{$check->id}/media/lock")->assertForbidden();
        $this->actingAs($night)->get("/buka-tutup/{$check->id}/media/lock")->assertOk();

        $stats = app(StoreCheckService::class)->scan(Carbon::parse('2026-09-15 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $stats['videos_deleted']);
        Storage::disk('local')->assertMissing('store-checks/x/video.webm');
        Storage::disk('local')->assertExists('store-checks/x/lock.jpg');
        $this->assertNotNull($check->fresh()->video_deleted_at);
    }

    public function test_pages_render_for_duty_employee_and_admin(): void
    {
        [$branch, , $night] = $this->storeWithTwoShifts();
        $this->actingAs($night)->get('/buka-tutup')->assertOk()->assertSee('Laporan tutup tempat usaha')->assertSee('Mulai rekam');
        $this->actingAs($night)->get('/attendance/today')->assertOk()->assertSee('bertugas tutup tempat usaha');
        $this->actingAs($night)->get('/buka-tutup/rekap')->assertForbidden();

        StoreCheck::create(['branch_id' => $branch->id, 'business_date' => '2026-09-15', 'type' => 'open', 'ai_status' => 'missing', 'anomaly_status' => 'open', 'ai_reason' => 'Laporan tidak dikirim.']);
        $this->actingAsAdmin();
        $this->get('/buka-tutup/rekap?date=2026-09-15&to=2026-09-15')->assertOk()->assertSee('Laporan tidak dikirim.')->assertSee('Tandai selesai');
    }

    public function test_without_gemini_key_report_goes_to_manual_review_not_anomaly(): void
    {
        config(['services.gemini.key' => null]);
        $result = app(StoreCheckAi::class)->analyze('close', []);
        $this->assertSame('manual', $result['status']);

        $parsed = StoreCheckAi::parse('```json {"status":"ok","confidence":0.4,"reason":"agak gelap"} ```');
        $this->assertSame('unclear', $parsed['status']);
    }

    public function test_co_duty_employee_can_view_media_while_unrelated_employee_is_forbidden(): void
    {
        [$branch, , $night, , $close] = $this->storeWithTwoShifts();
        $coDuty = $this->createUser(['branch_id' => $branch->id]);
        $this->createShift($coDuty, $branch, [
            'start_at' => $close->start_at,
            'end_at' => $close->end_at,
        ]);
        $unrelated = $this->createUser(['branch_id' => $branch->id]);
        Storage::disk('local')->put('store-checks/x/lock-coduty.jpg', 'foto');

        $check = StoreCheck::create([
            'branch_id' => $branch->id, 'business_date' => '2026-09-15', 'type' => 'close',
            'shift_id' => $close->id, 'user_id' => $night->id,
            'photo_lock_path' => 'store-checks/x/lock-coduty.jpg',
            'submitted_at' => now(), 'ai_status' => 'ok',
        ]);

        $this->actingAs($coDuty)->get("/buka-tutup/{$check->id}/media/lock")->assertOk();
        $this->actingAs($unrelated)->get("/buka-tutup/{$check->id}/media/lock")->assertForbidden();
    }

    public function test_scan_uses_provided_now_for_escalation_and_video_retention(): void
    {
        [$branch, , $night] = $this->storeWithTwoShifts();
        Http::fake(['lorium.test/*' => Http::response(['ok' => true])]);
        Storage::disk('local')->put('store-checks/x/video-future.webm', 'video');

        $overdue = StoreCheck::create([
            'branch_id' => $branch->id, 'business_date' => '2026-09-15', 'type' => 'close',
            'user_id' => $night->id, 'anomaly_status' => 'open',
            'proof_deadline_at' => Carbon::parse('2026-09-16 10:00:00', 'Asia/Jakarta'),
        ]);
        $oldVideo = StoreCheck::create([
            'branch_id' => $branch->id, 'business_date' => '2026-09-15', 'type' => 'open',
            'user_id' => $night->id, 'video_path' => 'store-checks/x/video-future.webm',
            'submitted_at' => Carbon::parse('2026-09-15 08:00:00', 'Asia/Jakarta'), 'ai_status' => 'ok',
        ]);

        // test clock masih 2026-09-15 21:30, tetapi parameter $now disimulasikan ke 2026-11-01 10:00.
        $stats = app(StoreCheckService::class)->scan(Carbon::parse('2026-11-01 10:00:00', 'Asia/Jakarta'));

        $this->assertSame(1, $stats['escalated']);
        $this->assertSame('escalated', $overdue->fresh()->anomaly_status);
        $this->assertSame(1, $stats['videos_deleted']);
        $this->assertSame('2026-11-01 10:00:00', $oldVideo->fresh()->video_deleted_at?->toDateTimeString());
    }
}
