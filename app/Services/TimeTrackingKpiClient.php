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
        return $this->forRangeBundle($fromDate, $toDate)['by_id'] ?? null;
    }

    /**
     * Mengambil data KPI Time Tracking yang diindeks berdasarkan hris_user_id dan
     * fallback email (untuk karyawan komputer pribadi yang belum ter-link HRIS ID).
     *
     * @return array{by_id: array<int, array<string, mixed>>, by_email: array<string, array<string, mixed>>}|null
     */
    public function forRangeBundle(string $fromDate, string $toDate): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        $key = "tt-kpi-v2:{$fromDate}:{$toDate}";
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
     * @return array{by_id: array<int, array<string, mixed>>, by_email: array<string, array<string, mixed>>}|null
     */
    private function fetch(string $fromDate, string $toDate): ?array
    {
        $base = rtrim((string) config('services.time_tracking.url'), '/');
        $pathQuery = '/api/integration/hris/kpi?fromDate=' . $fromDate . '&toDate=' . $toDate;
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $pathQuery, (string) config('services.time_tracking.secret'));
        $ref = 'TTKPI-' . substr(hash('sha256', $timestamp . $fromDate . $toDate), 0, 8);

        try {
            $response = Http::connectTimeout(2)->timeout(5)
                ->withHeaders(['X-HRG-Timestamp' => $timestamp, 'X-HRG-Signature' => $signature])
                ->get($base . $pathQuery);
            if (! $response->successful()) {
                Log::warning('Time Tracking menolak permintaan KPI.', [
                    'reference_code' => $ref,
                    'status' => $response->status(),
                ]);

                return null;
            }
            $employees = $response->json('employees');
            if (! is_array($employees)) {
                Log::warning('Respons KPI Time Tracking tidak valid.', ['reference_code' => $ref]);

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
                } elseif (($e['hris_user_id'] ?? null) === null && is_string($e['email'] ?? null)) {
                    $email = strtolower(trim($e['email']));
                    if ($email !== '') {
                        $byEmail[$email] = $e;
                    }
                }
            }

            return ['by_id' => $byId, 'by_email' => $byEmail];
        } catch (Throwable $e) {
            Log::warning('Ambil KPI Time Tracking gagal.', [
                'reference_code' => $ref,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
