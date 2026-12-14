<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mengambil KPI aktivitas komputer per karyawan dari server Time Tracking.
 * Permintaan GET ditandatangani HMAC-SHA256 atas "{timestamp}.{path?query}" dengan
 * rahasia yang sama seperti notifikasi presensi. Hasil di-cache 10 menit.
 * Bila server tidak diatur atau gagal, mengembalikan null: halaman KPI tetap tampil
 * dengan data presensi saja.
 */
class TimeTrackingKpiClient
{
    public function configured(): bool
    {
        return (string) config('services.time_tracking.url') !== '' && (string) config('services.time_tracking.secret') !== '';
    }

    /**
     * @return array<int, array<string, mixed>>|null  Kunci: id user HRIS.
     */
    public function forRange(string $fromDate, string $toDate): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        $key = "tt-kpi:{$fromDate}:{$toDate}";
        if (Cache::has($key)) {
            return Cache::get($key);
        }
        $data = $this->fetch($fromDate, $toDate);
        if ($data === null) {
            return null; // gagal: jangan di-cache, coba lagi di permintaan berikutnya
        }
        Cache::put($key, $data, 600);

        return $data;
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function fetch(string $fromDate, string $toDate): array
    {
        $base = rtrim((string) config('services.time_tracking.url'), '/');
        $pathQuery = '/api/integration/hris/kpi?fromDate=' . $fromDate . '&toDate=' . $toDate;
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $pathQuery, (string) config('services.time_tracking.secret'));

        try {
            $response = Http::connectTimeout(2)->timeout(5)
                ->withHeaders(['X-HRG-Timestamp' => $timestamp, 'X-HRG-Signature' => $signature])
                ->get($base . $pathQuery);
            if (! $response->successful()) {
                Log::warning('Time Tracking menolak permintaan KPI.', ['status' => $response->status()]);

                return null;
            }
            $out = [];
            foreach ((array) $response->json('employees', []) as $e) {
                if (is_array($e) && is_int($e['hris_user_id'] ?? null)) {
                    $out[$e['hris_user_id']] = $e;
                }
            }

            return $out;
        } catch (Throwable $e) {
            Log::warning('Ambil KPI Time Tracking gagal.', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
