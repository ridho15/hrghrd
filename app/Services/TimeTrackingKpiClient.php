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
    public function forRangeBundle(string $fromDate, string $toDate, bool $forceRefresh = false): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        $ver = (int) Cache::get('tt-kpi-ver', 1);
        $key = "tt-kpi-v3:{$ver}:{$fromDate}:{$toDate}";
        if ($forceRefresh) {
            Cache::forget($key);
        } elseif (Cache::has($key)) {
            return Cache::get($key);
        }

        $data = $this->fetch($fromDate, $toDate);
        if ($data === null) {
            return null; // gagal: jangan di-cache, coba lagi di permintaan berikutnya
        }
        Cache::put($key, $data, 600);

        return $data;
    }

    public function bumpCacheVersion(): void
    {
        $ver = (int) Cache::get('tt-kpi-ver', 1);
        Cache::forever('tt-kpi-ver', $ver + 1);
    }

    /**
     * Mengambil rincian KPI, top aplikasi/website, status agent, dan timeline interval satu karyawan.
     *
     * @return array<string, mixed>|null
     */
    public function forEmployeeDetail(int $hrisUserId, ?string $email, string $fromDate, string $toDate): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        $query = array_filter([
            'hris_user_id' => $hrisUserId,
            'email' => $email ? strtolower(trim($email)) : null,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
        ], fn ($v) => $v !== null && $v !== '');

        $pathQuery = '/api/integration/hris/kpi/employee?' . http_build_query($query);
        $json = $this->signedGet($pathQuery, 'TTKPIDET');

        if (! is_array($json) || ! array_key_exists('found', $json)) {
            return null;
        }

        return $json;
    }

    /**
     * Mengambil daftar aplikasi & website yang teramati beserta kategorinya dari server Time Tracking.
     *
     * @return array{rows: array<int, array<string, mixed>>, pagination: array<string, mixed>}|null
     */
    public function categories(string $q = '', string $category = '', int $page = 1, int $limit = 50): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        $params = array_filter([
            'q' => trim($q),
            'category' => trim($category),
            'page' => max(1, $page),
            'limit' => max(1, min(100, $limit)),
        ], fn ($v) => $v !== '');

        $json = $this->signedGet('/api/integration/hris/categories?' . http_build_query($params), 'TTCAT');

        if (! is_array($json) || ! is_array($json['rows'] ?? null)) {
            return null;
        }

        return $json;
    }

    /**
     * Memperbarui kategori aplikasi atau website pada server Time Tracking.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function updateCategory(string $appName, string $category): array
    {
        if (! $this->configured()) {
            return ['ok' => false, 'error' => 'Layanan Time Tracking belum diatur di konfigurasi server.'];
        }

        if (! in_array($category, ['productive', 'neutral', 'unproductive'], true)) {
            return ['ok' => false, 'error' => 'Kategori harus dipilih antara Produktif, Netral, atau Non-produktif.'];
        }

        $json = $this->signedPost('/api/integration/hris/categories', [
            'app_name' => trim($appName),
            'category' => $category,
        ], 'TTCATUPD');

        if ($json === null || ! ($json['ok'] ?? false)) {
            return ['ok' => false, 'error' => 'Perubahan kategori gagal disimpan ke layanan Time Tracking. Tunggu sebentar lalu coba lagi.'];
        }

        $this->bumpCacheVersion();

        return ['ok' => true, 'error' => null];
    }

    /**
     * @return array{by_id: array<int, array<string, mixed>>, by_email: array<string, array<string, mixed>>}|null
     */
    private function fetch(string $fromDate, string $toDate): ?array
    {
        $pathQuery = '/api/integration/hris/kpi?fromDate=' . $fromDate . '&toDate=' . $toDate;
        $json = $this->signedGet($pathQuery, 'TTKPI');
        if ($json === null) {
            return null;
        }

        $employees = $json['employees'] ?? null;
        if (! is_array($employees)) {
            Log::warning('Respons KPI Time Tracking tidak valid.');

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
    }

    /**
     * @return array<string, mixed>|null
     */
    private function signedGet(string $pathQuery, string $prefix): ?array
    {
        $base = rtrim((string) config('services.time_tracking.url'), '/');
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $pathQuery, (string) config('services.time_tracking.secret'));
        $ref = $prefix . '-' . substr(hash('sha256', $timestamp . $pathQuery), 0, 8);

        try {
            $response = Http::connectTimeout(2)->timeout(5)
                ->withHeaders(['X-HRG-Timestamp' => $timestamp, 'X-HRG-Signature' => $signature])
                ->get($base . $pathQuery);
            if (! $response->successful()) {
                Log::warning('Time Tracking menolak permintaan GET KPI.', [
                    'reference_code' => $ref,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $json = $response->json();

            return is_array($json) ? $json : null;
        } catch (Throwable $e) {
            Log::warning('Ambil data Time Tracking gagal.', [
                'reference_code' => $ref,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function signedPost(string $path, array $payload, string $prefix): ?array
    {
        $base = rtrim((string) config('services.time_tracking.url'), '/');
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, (string) config('services.time_tracking.secret'));
        $ref = $prefix . '-' . substr(hash('sha256', $timestamp . $path), 0, 8);

        try {
            $response = Http::connectTimeout(2)->timeout(5)
                ->withHeaders(['X-HRG-Timestamp' => $timestamp, 'X-HRG-Signature' => $signature])
                ->withBody($body, 'application/json')
                ->post($base . $path);
            if (! $response->successful()) {
                Log::warning('Time Tracking menolak pembaruan KPI.', [
                    'reference_code' => $ref,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $json = $response->json();

            return is_array($json) ? $json : null;
        } catch (Throwable $e) {
            Log::warning('Pembaruan data Time Tracking gagal.', [
                'reference_code' => $ref,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
