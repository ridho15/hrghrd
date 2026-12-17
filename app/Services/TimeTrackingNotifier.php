<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Memberi tahu server Time Tracking setiap ada absen masuk/pulang.
 *
 * Absen masuk lewat QR yang tampil di komputer bersama membawa kode komputer
 * (bagian ketiga payload QR, misal "JKT01:12345678:DEV-ABCD2345"). Server Time
 * Tracking lalu mencatat aktivitas komputer itu atas nama karyawan ini sampai ia
 * absen pulang. Permintaan ditandatangani HMAC-SHA256 atas "{timestamp}.{body}".
 * Kegagalan hanya dicatat di log: presensi tetap berhasil.
 */
final class TimeTrackingNotifier
{
    public const DEVICE_PREFIX = 'DEV-';

    /**
     * Ambil kode komputer dari payload QR mentah, atau null bila tidak ada.
     */
    public static function deviceFromQr(?string $raw): ?string
    {
        $parts = explode(':', strtoupper(trim((string) $raw)));
        $candidate = $parts[2] ?? '';

        if (preg_match('/^' . self::DEVICE_PREFIX . '([A-Z0-9]{4,16})$/', $candidate, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    public function attendance(object $user, string $action, ?string $deviceCode, ?CarbonInterface $at = null, ?string $branchCode = null): void
    {
        $url = rtrim((string) config('services.time_tracking.url'), '/');
        $secret = (string) config('services.time_tracking.secret');

        if ($url === '' || $secret === '') {
            return;
        }

        // Karyawan non-PC (mis. OB) tetap absen normal di HRD, tetapi tidak mengklaim sesi komputer bersama.
        if ($action === 'in' && method_exists($user, 'tracksPc') && ! $user->tracksPc()) {
            return;
        }

        $normalizedBranch = $branchCode !== null && trim($branchCode) !== '' ? strtoupper(trim($branchCode)) : null;

        // Absen masuk tanpa kode komputer maupun kode cabang tidak mengubah apa pun di Time Tracking.
        if ($action === 'in' && ! $deviceCode && ! $normalizedBranch) {
            return;
        }

        // Koreksi presensi historis (> 6 hari lalu) tidak boleh mengganggu sesi aktif hari ini.
        if ($at !== null && $at->lt(now()->subDays(6))) {
            return;
        }

        $instant = $at !== null && $at->gt(now()) ? now() : ($at ?? now());

        $body = json_encode([
            'event' => $action === 'in' ? 'check_in' : 'check_out',
            'user' => [
                'id' => (int) $user->id,
                'email' => $user->email ?? null,
                'name' => $user->name ?? null,
            ],
            'device_code' => $deviceCode,
            'branch_code' => $normalizedBranch,
            'at' => $instant->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        try {
            $response = Http::connectTimeout(3)
                ->timeout(5)
                ->retry(2, 50, null, false)
                ->withHeaders([
                    'X-HRG-Timestamp' => $timestamp,
                    'X-HRG-Signature' => $signature,
                ])
                ->withBody($body, 'application/json')
                ->post($url . '/api/integration/hris/attendance');

            if (! $response->successful()) {
                Log::warning('Time Tracking menolak notifikasi presensi.', ['status' => $response->status(), 'user_id' => $user->id]);
            }
        } catch (Throwable $e) {
            Log::warning('Notifikasi presensi ke Time Tracking gagal.', ['error' => $e->getMessage(), 'user_id' => $user->id]);
        }
    }
}
