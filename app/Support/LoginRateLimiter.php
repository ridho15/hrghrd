<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LoginRateLimiter
{
    public const int WEB_MAX_ATTEMPTS = 5;

    public const int API_MAX_ATTEMPTS = 10;

    public const int IP_MAX_ATTEMPTS = 30;

    public const int ACCOUNT_DECAY_SECONDS = 900;

    public const int IP_DECAY_SECONDS = 60;

    public static function resolveUser(string $identifier): ?User
    {
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            return null;
        }

        $lower = Str::lower($trimmed);

        return User::query()
            ->whereRaw('LOWER(email) = ?', [$lower])
            ->orWhereRaw('LOWER(username) = ?', [$lower])
            ->first();
    }

    /**
     * Memastikan percobaan login belum melewati batas per akun maupun per IP.
     *
     * @throws ValidationException
     * @throws HttpResponseException
     */
    public static function ensureWithinLimits(Request $request, string $channel, string $identifier): ?User
    {
        $user = self::resolveUser($identifier);
        $ip = (string) ($request->ip() ?: 'unknown');

        if ($user instanceof User) {
            self::rememberUserIp($user->id, $ip);
        }

        $accountKey = self::accountKey($channel, $identifier, $user);
        $maxAttempts = self::maxAttemptsForChannel($channel);

        if (RateLimiter::tooManyAttempts($accountKey, $maxAttempts)) {
            self::throwLimitExceeded($request, $channel, RateLimiter::availableIn($accountKey));
        }

        $ipKey = self::ipKey($channel, $ip);
        if (RateLimiter::tooManyAttempts($ipKey, self::IP_MAX_ATTEMPTS)) {
            self::throwLimitExceeded($request, $channel, RateLimiter::availableIn($ipKey));
        }

        return $user;
    }

    public static function hit(Request $request, string $channel, string $identifier, ?User $user = null): void
    {
        $resolvedUser = $user ?? self::resolveUser($identifier);
        $ip = (string) ($request->ip() ?: 'unknown');

        if ($resolvedUser instanceof User) {
            self::rememberUserIp($resolvedUser->id, $ip);
        }

        RateLimiter::hit(self::accountKey($channel, $identifier, $resolvedUser), self::ACCOUNT_DECAY_SECONDS);
        RateLimiter::hit(self::ipKey($channel, $ip), self::IP_DECAY_SECONDS);
    }

    public static function clearOnSuccess(Request $request, string $channel, User $user, string $identifier): void
    {
        RateLimiter::clear(self::accountKey($channel, $identifier, $user));
        RateLimiter::clear(self::identifierKey($channel, $identifier));
    }

    public static function isRateLimited(User $user): bool
    {
        if (
            RateLimiter::tooManyAttempts(self::userKey('web', $user->id), self::WEB_MAX_ATTEMPTS)
            || RateLimiter::tooManyAttempts(self::userKey('api', $user->id), self::API_MAX_ATTEMPTS)
        ) {
            return true;
        }

        foreach (self::userIdentifiers($user) as $identifier) {
            if (
                RateLimiter::tooManyAttempts(self::identifierKey('web', $identifier), self::WEB_MAX_ATTEMPTS)
                || RateLimiter::tooManyAttempts(self::identifierKey('api', $identifier), self::API_MAX_ATTEMPTS)
            ) {
                return true;
            }
        }

        foreach (self::rememberedUserIps($user->id) as $ip) {
            if (
                RateLimiter::tooManyAttempts(self::ipKey('web', $ip), self::IP_MAX_ATTEMPTS)
                || RateLimiter::tooManyAttempts(self::ipKey('api', $ip), self::IP_MAX_ATTEMPTS)
                || RateLimiter::tooManyAttempts(md5('login-webip:' . $ip), self::IP_MAX_ATTEMPTS)
                || RateLimiter::tooManyAttempts(md5('login-apiip:' . $ip), self::IP_MAX_ATTEMPTS)
            ) {
                return true;
            }
        }

        return RateLimiter::tooManyAttempts('device-reset' . sha1((string) $user->id), 5)
            || RateLimiter::tooManyAttempts('change-password' . sha1((string) $user->id), 5);
    }

    /**
     * Menghapus seluruh bucket rate limit login dan aksi sensitif milik akun pegawai.
     *
     * @return array{cleared_keys: int, cleared_ips: int}
     */
    public static function clearForUser(User $user): array
    {
        $keys = [
            self::userKey('web', $user->id),
            self::userKey('api', $user->id),
            'device-reset' . sha1((string) $user->id),
            'change-password' . sha1((string) $user->id),
        ];

        foreach (self::userIdentifiers($user) as $identifier) {
            $keys[] = self::identifierKey('web', $identifier);
            $keys[] = self::identifierKey('api', $identifier);
        }

        $ips = self::rememberedUserIps($user->id);
        foreach ($ips as $ip) {
            $keys[] = self::ipKey('web', $ip);
            $keys[] = self::ipKey('api', $ip);
            $keys[] = md5('login-webip:' . $ip);
            $keys[] = md5('login-apiip:' . $ip);
        }

        $uniqueKeys = array_values(array_unique($keys));
        foreach ($uniqueKeys as $key) {
            RateLimiter::clear($key);
        }

        Cache::forget(self::userIpsCacheKey($user->id));

        return [
            'cleared_keys' => count($uniqueKeys),
            'cleared_ips' => count($ips),
        ];
    }

    private static function maxAttemptsForChannel(string $channel): int
    {
        return $channel === 'api' ? self::API_MAX_ATTEMPTS : self::WEB_MAX_ATTEMPTS;
    }

    private static function accountKey(string $channel, string $identifier, ?User $user): string
    {
        if ($user instanceof User) {
            return self::userKey($channel, $user->id);
        }

        return self::identifierKey($channel, $identifier);
    }

    private static function userKey(string $channel, int $userId): string
    {
        return "login:{$channel}:user:{$userId}";
    }

    private static function identifierKey(string $channel, string $identifier): string
    {
        return "login:{$channel}:id:" . sha1(Str::lower(trim($identifier)));
    }

    private static function ipKey(string $channel, string $ip): string
    {
        return "login:{$channel}:ip:" . sha1($ip);
    }

    private static function userIpsCacheKey(int $userId): string
    {
        return "login:user-ips:{$userId}";
    }

    /**
     * @return array<int, string>
     */
    private static function userIdentifiers(User $user): array
    {
        $identifiers = [];
        if (is_string($user->email) && trim($user->email) !== '') {
            $identifiers[] = trim($user->email);
        }
        if (is_string($user->username) && trim($user->username) !== '') {
            $identifiers[] = trim($user->username);
        }

        return $identifiers;
    }

    private static function rememberUserIp(int $userId, string $ip): void
    {
        if ($ip === '' || $ip === 'unknown') {
            return;
        }

        $ips = self::rememberedUserIps($userId);
        if (! in_array($ip, $ips, true)) {
            $ips[] = $ip;
            if (count($ips) > 10) {
                $ips = array_slice($ips, -10);
            }
            Cache::put(self::userIpsCacheKey($userId), $ips, now()->addMinutes(30));
        }
    }

    /**
     * @return array<int, string>
     */
    private static function rememberedUserIps(int $userId): array
    {
        $cached = Cache::get(self::userIpsCacheKey($userId), []);

        return is_array($cached) ? array_values(array_filter($cached, 'is_string')) : [];
    }

    private static function formatWaitTime(int $seconds): string
    {
        $safeSeconds = max(1, $seconds);
        if ($safeSeconds >= 60) {
            $minutes = (int) ceil($safeSeconds / 60);

            return "{$minutes} menit";
        }

        return "{$safeSeconds} detik";
    }

    /**
     * @throws ValidationException
     * @throws HttpResponseException
     */
    private static function throwLimitExceeded(Request $request, string $channel, int $seconds): never
    {
        $waitText = self::formatWaitTime($seconds);
        $message = "Terlalu banyak percobaan login. Tunggu sekitar {$waitText} lalu coba lagi, atau minta Admin HRD mereset batas percobaan akun Anda.";

        if ($channel === 'api' || $request->is('api/*') || $request->expectsJson()) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => $message,
                'retry_after' => max(1, $seconds),
            ], 429, [
                'Retry-After' => (string) max(1, $seconds),
            ]));
        }

        throw ValidationException::withMessages([
            'login' => [$message],
        ]);
    }
}
