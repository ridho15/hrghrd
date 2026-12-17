<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Position;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Menyelaraskan akun HRIS (employee & manager) serta komputer bersama cabang
 * ke server Time Tracking melalui endpoint bertanda tangan HMAC-SHA256.
 */
final class TimeTrackingSyncService
{
    /** @var array<int, string> */
    public const SYNCED_ROLES = ['employee', 'manager'];

    public function configured(): bool
    {
        return trim((string) config('services.time_tracking.url')) !== ''
            && (string) config('services.time_tracking.secret') !== '';
    }

    public function publicUrl(): string
    {
        $public = trim((string) config('services.time_tracking.public_url'));
        if ($public !== '') {
            return rtrim($public, '/');
        }

        return rtrim((string) config('services.time_tracking.url'), '/');
    }

    public function shouldSyncUser(User $user): bool
    {
        return in_array((string) $user->role, self::SYNCED_ROLES, true);
    }

    public function shouldTrackPc(User $user): bool
    {
        return $this->shouldSyncUser($user) && $user->tracksPc();
    }

    public function syncUser(User $user): bool
    {
        if (! $this->configured()) {
            return false;
        }

        if (! $this->shouldSyncUser($user) && ($user->wasRecentlyCreated || ! $user->wasChanged('role'))) {
            return false;
        }

        $user->loadMissing(['branch', 'position']);
        $payload = $this->userPayload($user, $this->shouldTrackPc($user) && (bool) $user->active);

        return $this->postSync([], [$payload]) !== null;
    }

    public function syncPositionUsers(Position $position): void
    {
        if (! $this->configured()) {
            return;
        }

        $users = User::with(['branch', 'position'])
            ->where('position_id', $position->id)
            ->whereIn('role', self::SYNCED_ROLES)
            ->orderBy('id')
            ->get()
            ->map(fn (User $u): array => $this->userPayload($u, (bool) $u->active && $u->tracksPc()))
            ->all();

        if ($users !== []) {
            $this->postSync([], $users);
        }
    }

    public function deactivateDeletedUser(User $user): bool
    {
        if (! $this->configured()) {
            return false;
        }

        return $this->postSync([], [$this->userPayload($user, false)]) !== null;
    }

    public function syncBranch(Branch $branch): bool
    {
        if (! $this->configured()) {
            return false;
        }

        return $this->postSync([$this->branchPayload($branch)], []) !== null;
    }

    /**
     * @return array{ok: bool, branches: int, users: int}
     */
    public function syncAll(): array
    {
        if (! $this->configured()) {
            return ['ok' => false, 'branches' => 0, 'users' => 0];
        }

        $branches = Branch::orderBy('id')->get()
            ->map(fn (Branch $b): array => $this->branchPayload($b))
            ->all();

        $users = User::with(['branch', 'position'])
            ->whereIn('role', self::SYNCED_ROLES)
            ->orderBy('id')
            ->get()
            ->map(fn (User $u): array => $this->userPayload($u, (bool) $u->active && $u->tracksPc()))
            ->all();

        $res = $this->postSync($branches, $users);
        if ($res === null) {
            return ['ok' => false, 'branches' => 0, 'users' => 0];
        }

        return [
            'ok' => true,
            'branches' => (int) ($res['branches_synced'] ?? count($branches)),
            'users' => (int) ($res['users_synced'] ?? count($users)),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function employeeTracker(User $user): ?array
    {
        if (! $this->configured() || ! $this->shouldTrackPc($user)) {
            return null;
        }

        $data = $this->getSigned('/api/integration/hris/employees/' . (int) $user->id);
        if ($data === null) {
            $this->syncUser($user);
            $data = $this->getSigned('/api/integration/hris/employees/' . (int) $user->id);
        }

        return is_array($data['employee'] ?? null) ? $data['employee'] : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function regenerateEmployeeToken(User $user): ?array
    {
        if (! $this->configured() || ! $this->shouldTrackPc($user)) {
            return null;
        }

        $this->syncUser($user);
        $data = $this->postSigned('/api/integration/hris/employees/' . (int) $user->id . '/token', []);

        return is_array($data['employee'] ?? null) ? $data['employee'] : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function branchDevices(Branch $branch): array
    {
        if (! $this->configured()) {
            return [];
        }

        $path = '/api/integration/hris/branches/' . rawurlencode(strtoupper($branch->code)) . '/devices';
        $data = $this->getSigned($path);
        $devices = is_array($data['devices'] ?? null) ? $data['devices'] : [];

        if ($devices === [] && (bool) $branch->active) {
            $this->syncBranch($branch);
            $data = $this->getSigned($path);
            $devices = is_array($data['devices'] ?? null) ? $data['devices'] : [];
        }

        return $devices;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function createBranchDevice(Branch $branch, string $label): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        $this->syncBranch($branch);
        $path = '/api/integration/hris/branches/' . rawurlencode(strtoupper($branch->code)) . '/devices';
        $data = $this->postSigned($path, [
            'label' => trim($label),
            'kiosk_url' => route('kiosk.qr', $branch->code),
        ]);

        return is_array($data['device'] ?? null) ? $data['device'] : null;
    }

    /**
     * @return array{id: int, name: string, email: ?string, department: ?string, position: ?string, active: bool}
     */
    private function userPayload(User $user, bool $active): array
    {
        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => $user->email ?: null,
            'department' => $user->branch?->name,
            'position' => $user->position?->name,
            'active' => $active,
        ];
    }

    /**
     * @return array{code: string, name: string, active: bool, kiosk_url: string}
     */
    private function branchPayload(Branch $branch): array
    {
        return [
            'code' => strtoupper(trim((string) $branch->code)),
            'name' => (string) $branch->name,
            'active' => (bool) ($branch->active ?? true),
            'kiosk_url' => route('kiosk.qr', $branch->code),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $branches
     * @param  array<int, array<string, mixed>>  $users
     * @return array<string, mixed>|null
     */
    private function postSync(array $branches, array $users): ?array
    {
        return $this->postSigned('/api/integration/hris/sync', [
            'branches' => $branches,
            'users' => $users,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getSigned(string $pathQuery): ?array
    {
        $base = rtrim((string) config('services.time_tracking.url'), '/');
        $secret = (string) config('services.time_tracking.secret');
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $pathQuery, $secret);
        $ref = 'TTSYNC-' . substr(hash('sha256', $timestamp . $pathQuery), 0, 8);

        try {
            $response = Http::connectTimeout(2)
                ->timeout(5)
                ->withHeaders(['X-HRG-Timestamp' => $timestamp, 'X-HRG-Signature' => $signature])
                ->get($base . $pathQuery);

            if (! $response->successful()) {
                if ($response->status() !== 404) {
                    Log::warning('Time Tracking menolak permintaan GET sinkronisasi.', [
                        'reference_code' => $ref,
                        'status' => $response->status(),
                    ]);
                }

                return null;
            }

            $json = $response->json();

            return is_array($json) ? $json : null;
        } catch (Throwable $e) {
            Log::warning('Gagal menghubungi Time Tracking untuk bacaan data.', [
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
    private function postSigned(string $path, array $payload): ?array
    {
        $base = rtrim((string) config('services.time_tracking.url'), '/');
        $secret = (string) config('services.time_tracking.secret');
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        $ref = 'TTSYNC-' . substr(hash('sha256', $timestamp . $path), 0, 8);

        try {
            $response = Http::connectTimeout(2)
                ->timeout(5)
                ->withHeaders(['X-HRG-Timestamp' => $timestamp, 'X-HRG-Signature' => $signature])
                ->withBody($body, 'application/json')
                ->post($base . $path);

            if (! $response->successful()) {
                Log::warning('Time Tracking menolak permintaan sinkronisasi.', [
                    'reference_code' => $ref,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $json = $response->json();

            return is_array($json) ? $json : null;
        } catch (Throwable $e) {
            Log::warning('Sinkronisasi ke Time Tracking gagal.', [
                'reference_code' => $ref,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
