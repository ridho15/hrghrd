<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Poin KPI balas cepat chat media sosial (DM & komentar Instagram) dari LRMsmm.
 * Permintaan GET ditandatangani HMAC-SHA256 atas "{timestamp}.{path?query}",
 * sama seperti Time Tracking. Hasil di-cache 10 menit. Bila LRMsmm tidak diatur
 * atau gagal, mengembalikan null dan KPI tetap dihitung tanpa komponen ini.
 */
class SocialReplyKpiClient
{
    public function configured(): bool
    {
        return (string) config('services.lrmsmm_kpi.url') !== '' && (string) config('services.lrmsmm_kpi.secret') !== '';
    }

    /**
     * @return array{by_id: array<int, array<string, mixed>>, by_email: array<string, array<string, mixed>>}|null
     */
    public function forRange(string $fromDate, string $toDate, bool $forceRefresh = false): ?array
    {
        if (! $this->configured()) {
            return null;
        }
        $key = "lrmsmm-kpi-v1:{$fromDate}:{$toDate}";
        $failKey = "{$key}:fail";
        if ($forceRefresh) {
            Cache::forget($key);
            Cache::forget($failKey);
        } elseif (Cache::has($key)) {
            return Cache::get($key);
        } elseif (Cache::has($failKey)) {
            return null;
        }
        $data = $this->fetch($fromDate, $toDate);
        if ($data !== null) {
            Cache::put($key, $data, 600);
        } else {
            Cache::put($failKey, true, 60);
        }

        return $data;
    }

    /**
     * @param  array{by_id: array<int, array<string, mixed>>, by_email: array<string, array<string, mixed>>}|null  $bundle
     * @return array<string, mixed>|null
     */
    public static function pick(?array $bundle, int $userId, ?string $email): ?array
    {
        if ($bundle === null) {
            return null;
        }
        $email = $email ? strtolower(trim($email)) : '';

        return $bundle['by_id'][$userId] ?? ($email !== '' ? ($bundle['by_email'][$email] ?? null) : null);
    }

    private function fetch(string $fromDate, string $toDate): ?array
    {
        $base = rtrim((string) config('services.lrmsmm_kpi.url'), '/');
        $pathQuery = '/integrations/hrd/reply-kpi?fromDate=' . $fromDate . '&toDate=' . $toDate;
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $pathQuery, (string) config('services.lrmsmm_kpi.secret'));

        try {
            $response = Http::connectTimeout(2)->timeout(8)
                ->withHeaders(['X-HRG-Timestamp' => $timestamp, 'X-HRG-Signature' => $signature])
                ->get($base . $pathQuery);
            if (! $response->successful()) {
                Log::warning('LRMsmm menolak permintaan KPI balas cepat.', ['status' => $response->status()]);

                return null;
            }
            $employees = $response->json('employees');
        } catch (Throwable $e) {
            Log::warning('Ambil KPI balas cepat dari LRMsmm gagal.', ['error' => $e->getMessage()]);

            return null;
        }
        if (! is_array($employees)) {
            return null;
        }

        $byId = [];
        $byEmail = [];
        foreach ($employees as $e) {
            if (! is_array($e)) {
                continue;
            }
            if (is_int($e['hris_user_id'] ?? null)) {
                $byId[$e['hris_user_id']] = $e;
            } elseif (is_string($e['email'] ?? null) && trim($e['email']) !== '') {
                // Staf yang belum login LRMsmm lewat HRD dicocokkan dengan email.
                $byEmail[strtolower(trim($e['email']))] ??= $e;
            }
        }

        return ['by_id' => $byId, 'by_email' => $byEmail];
    }
}
