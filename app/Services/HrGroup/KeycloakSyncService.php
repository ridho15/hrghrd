<?php

namespace App\Services\HrGroup;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\HrGroupLink;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Menyelaraskan data Brand, Unit (Cabang), Staf Aktif, dan kredensial HRD
 * secara otomatis ke Admin Portal & Keycloak IAM via HMAC-SHA256.
 */
final class KeycloakSyncService
{
    public const MAX_CLOCK_SKEW_SECONDS = 300;

    public function configured(): bool
    {
        $enabled = config('services.hrgroup.sync_enabled', true);
        if (! filter_var($enabled, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        return trim((string) config('services.hrgroup.portal_url')) !== ''
            && (string) config('services.hrgroup.sync_secret') !== '';
    }

    public function syncBrand(Brand $brand): bool
    {
        if (! $this->configured()) {
            return false;
        }

        return $this->postSync([$this->brandPayload($brand)], [], []) !== null;
    }

    public function syncBranch(Branch $branch): bool
    {
        if (! $this->configured()) {
            return false;
        }

        $branch->loadMissing('brand');

        return $this->postSync([], [$this->branchPayload($branch)], []) !== null;
    }

    public function syncUser(User $user): bool
    {
        if (! $this->configured()) {
            return false;
        }

        $user->loadMissing(['branch.brand', 'brand', 'hrGroupLink']);

        // Jangan membuat akun SSO untuk kandidat baru yang belum menyelesaikan onboarding
        if ($user->isCandidate() && ! $user->hrGroupLink) {
            return false;
        }

        $res = $this->postSync([], [], [$this->userPayload($user)]);
        if ($res === null) {
            return false;
        }

        $this->persistLinks($res['links'] ?? []);

        return true;
    }

    public function deactivateDeletedUser(User $user): bool
    {
        if (! $this->configured()) {
            return false;
        }

        $user->loadMissing(['branch.brand', 'brand', 'hrGroupLink']);
        $payload = $this->userPayload($user);
        $payload['active'] = false;

        return $this->postSync([], [], [$payload]) !== null;
    }

    public function syncCredentials(User $user, string $plainPassword): bool
    {
        if (! $this->configured() || $plainPassword === '') {
            return false;
        }

        if ($user->isCandidate() || ! $user->isEmployedOn(now('Asia/Jakarta')->toDateString())) {
            return false;
        }

        $user->loadMissing(['branch.brand', 'brand', 'hrGroupLink']);
        if (! $user->hrGroupLink) {
            $this->syncUser($user);
            $user->refresh();
            $user->loadMissing('hrGroupLink');
        }

        $res = $this->postSigned('/api/integration/hrd/sync-credentials', [
            'hrg_sub' => $user->hrGroupLink?->hrg_sub,
            'hrd_user_id' => (int) $user->id,
            'email' => $user->email,
            'username' => $user->username,
            'password' => $plainPassword,
        ], 3);

        if ($res === null) {
            return false;
        }

        $sub = (string) ($res['hrgSub'] ?? $user->hrGroupLink?->hrg_sub ?? '');
        if ($sub !== '') {
            HrGroupLink::updateOrCreate(
                ['user_id' => $user->id],
                ['hrg_sub' => $sub, 'password_synced_at' => now()]
            );
        }

        return true;
    }

    public function resetDailyDoseRateLimitConfigured(): bool
    {
        $baseUrl = rtrim((string) config('services.hrgroup.dailydose_url'), '/');
        $secret = $this->dailyDoseSecret();

        return $baseUrl !== '' && $secret !== '';
    }

    /**
     * Mengirim permintaan bertanda tangan HMAC-SHA256 ke Daily Dose API untuk
     * menghapus rate limit login milik akun pegawai terkait.
     *
     * @return array{configured: bool, ok: bool, status: ?int}
     */
    public function resetDailyDoseRateLimit(User $user): array
    {
        $baseUrl = rtrim((string) config('services.hrgroup.dailydose_url'), '/');
        $secret = $this->dailyDoseSecret();
        if ($baseUrl === '' || $secret === '') {
            return ['configured' => false, 'ok' => false, 'status' => null];
        }

        $identifiers = array_values(array_filter([
            is_string($user->email) ? trim($user->email) : '',
            is_string($user->username) ? trim($user->username) : '',
        ], static fn (string $v): bool => $v !== ''));

        if ($identifiers === []) {
            return ['configured' => true, 'ok' => false, 'status' => null];
        }

        $body = json_encode([
            'identifiers' => $identifiers,
            'email' => $user->email ?: null,
            'username' => $user->username ?: null,
            'clearOrigin' => true,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($body === false) {
            return ['configured' => true, 'ok' => false, 'status' => null];
        }

        // Endpoint verifyHrgSignature di Daily Dose memakai epoch detik (window +-300 detik).
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        try {
            $response = Http::connectTimeout(3)
                ->timeout(6)
                ->withHeaders([
                    'X-HRG-Timestamp' => $timestamp,
                    'X-HRG-Signature' => $signature,
                ])
                ->withBody($body, 'application/json')
                ->post($baseUrl . '/api/v1/integrations/hr-group/reset-rate-limit');

            if (! $response->successful()) {
                Log::warning('Reset rate limit ke Daily Dose ditolak.', [
                    'user_id' => $user->id,
                    'status' => $response->status(),
                ]);

                return ['configured' => true, 'ok' => false, 'status' => $response->status()];
            }

            return ['configured' => true, 'ok' => true, 'status' => $response->status()];
        } catch (Throwable $e) {
            Log::warning('Reset rate limit ke Daily Dose gagal dihubungi.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return ['configured' => true, 'ok' => false, 'status' => null];
        }
    }

    private function dailyDoseSecret(): string
    {
        $candidates = [
            config('services.hrgroup.dailydose_secret'),
            config('services.hrgroup.sync_secret'),
            config('services.hrgroup.client_secret'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    /**
     * @return array{ok: bool, brands: int, branches: int, created: int, updated: int, deactivated: int, skipped: int}
     */
    public function syncAll(): array
    {
        $empty = [
            'ok' => false,
            'brands' => 0,
            'branches' => 0,
            'created' => 0,
            'updated' => 0,
            'deactivated' => 0,
            'skipped' => 0,
        ];

        if (! $this->configured()) {
            return $empty;
        }

        $brands = Brand::orderBy('id')->get()
            ->map(fn (Brand $b): array => $this->brandPayload($b))
            ->all();

        $branches = Branch::with('brand')->orderBy('id')->get()
            ->map(fn (Branch $br): array => $this->branchPayload($br))
            ->all();

        // Tahap 1: pastikan master Brand & Unit ada di Keycloak
        $orgRes = $this->postSync($brands, $branches, []);
        if ($orgRes === null) {
            return $empty;
        }

        $created = 0;
        $updated = 0;
        $deactivated = 0;
        $skipped = 0;

        User::with(['branch.brand', 'brand', 'hrGroupLink'])
            ->orderBy('id')
            ->chunk(40, function ($chunk) use (&$created, &$updated, &$deactivated, &$skipped): void {
                $userPayloads = $chunk
                    ->reject(fn (User $u): bool => $u->isCandidate() && ! $u->hrGroupLink)
                    ->map(fn (User $u): array => $this->userPayload($u))
                    ->values()
                    ->all();

                if ($userPayloads === []) {
                    return;
                }

                $res = $this->postSync([], [], $userPayloads);
                if ($res !== null) {
                    $created += (int) ($res['created'] ?? 0);
                    $updated += (int) ($res['updated'] ?? 0);
                    $deactivated += (int) ($res['deactivated'] ?? 0);
                    $skipped += (int) ($res['skipped'] ?? 0);
                    $this->persistLinks($res['links'] ?? []);
                }
            });

        return [
            'ok' => true,
            'brands' => count($brands),
            'branches' => count($branches),
            'created' => $created,
            'updated' => $updated,
            'deactivated' => $deactivated,
            'skipped' => $skipped,
        ];
    }

    public function verifyIncomingHmac(Request $request): bool
    {
        $secret = (string) config('services.hrgroup.sync_secret');
        if ($secret === '') {
            return false;
        }

        $timestamp = trim((string) $request->header('X-HRG-Timestamp', ''));
        $signature = strtolower(trim((string) $request->header('X-HRG-Signature', '')));

        if ($timestamp === '' || $signature === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        $tsSeconds = strlen($timestamp) > 10 ? (int) floor(((int) $timestamp) / 1000) : (int) $timestamp;
        if (abs(now()->timestamp - $tsSeconds) > self::MAX_CLOCK_SKEW_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * @return array{id: int, code: string, name: string, active: bool}
     */
    private function brandPayload(Brand $brand): array
    {
        return [
            'id' => (int) $brand->id,
            'code' => strtoupper(trim((string) $brand->code)),
            'name' => (string) $brand->name,
            'active' => (bool) ($brand->active ?? true),
        ];
    }

    /**
     * @return array{id: int, code: string, name: string, brand_id: ?int, brand_code: ?string, brand_name: ?string, active: bool}
     */
    private function branchPayload(Branch $branch): array
    {
        return [
            'id' => (int) $branch->id,
            'code' => strtoupper(trim((string) $branch->code)),
            'name' => (string) $branch->name,
            'brand_id' => $branch->brand_id ? (int) $branch->brand_id : null,
            'brand_code' => $branch->brand ? strtoupper(trim((string) $branch->brand->code)) : null,
            'brand_name' => $branch->brand?->name,
            'active' => (bool) ($branch->active ?? true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        $brandCode = null;
        $brandName = null;
        $unitCode = null;
        $unitName = null;

        if ($user->role === 'brand_admin' && $user->brand) {
            $brandCode = strtoupper(trim((string) $user->brand->code));
            $brandName = (string) $user->brand->name;
        } elseif ($user->branch) {
            $unitCode = strtoupper(trim((string) $user->branch->code));
            $unitName = (string) $user->branch->name;
            $brandCode = $user->branch->brand
                ? strtoupper(trim((string) $user->branch->brand->code))
                : 'HRGROUP';
            $brandName = $user->branch->brand?->name ?? 'HR Group Pusat';
        } elseif ($user->brand) {
            $brandCode = strtoupper(trim((string) $user->brand->code));
            $brandName = (string) $user->brand->name;
        }

        return [
            'hrd_user_id' => (int) $user->id,
            'username' => $user->username ?: null,
            'email' => (string) $user->email,
            'name' => (string) $user->name,
            'hrd_role' => (string) $user->role,
            'employment_status' => (string) ($user->employment_status ?? 'active'),
            'active' => (bool) $user->active,
            'ended_at' => $user->ended_at?->toDateString(),
            'is_test' => (bool) ($user->is_test ?? false),
            'all_brands' => in_array((string) $user->role, ['admin', 'hr'], true),
            'brand_code' => $brandCode,
            'brand_name' => $brandName,
            'unit_code' => $unitCode,
            'unit_name' => $unitName,
            'hrg_sub' => $user->hrGroupLink?->hrg_sub,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $brands
     * @param  array<int, array<string, mixed>>  $branches
     * @param  array<int, array<string, mixed>>  $users
     * @return array<string, mixed>|null
     */
    private function postSync(array $brands, array $branches, array $users): ?array
    {
        return $this->postSigned('/api/integration/hrd/sync', [
            'brands' => $brands,
            'branches' => $branches,
            'users' => $users,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function postSigned(string $path, array $payload, int $timeoutSeconds = 12): ?array
    {
        $baseUrl = rtrim((string) config('services.hrgroup.portal_url'), '/');
        $secret = (string) config('services.hrgroup.sync_secret');
        if ($baseUrl === '' || $secret === '') {
            return null;
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            return null;
        }

        $timestamp = (string) (now()->timestamp * 1000);
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        try {
            $response = Http::connectTimeout(3)
                ->timeout($timeoutSeconds)
                ->withHeaders([
                    'X-HRG-Timestamp' => $timestamp,
                    'X-HRG-Signature' => $signature,
                ])
                ->withBody($body, 'application/json')
                ->post($baseUrl . $path);

            if (! $response->successful()) {
                Log::warning('Sinkronisasi ke Admin Portal HR Group ditolak.', [
                    'path' => $path,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $json = $response->json();

            return is_array($json['data'] ?? null) ? $json['data'] : [];
        } catch (Throwable $e) {
            Log::warning('Sinkronisasi ke Admin Portal HR Group gagal dihubungi.', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $links
     */
    private function persistLinks(array $links): void
    {
        foreach ($links as $item) {
            $uid = (int) ($item['hrd_user_id'] ?? 0);
            $sub = trim((string) ($item['hrg_sub'] ?? ''));
            if ($uid > 0 && $sub !== '') {
                HrGroupLink::updateOrCreate(
                    ['user_id' => $uid],
                    ['hrg_sub' => $sub, 'org_synced_at' => now()]
                );
            }
        }
    }
}
