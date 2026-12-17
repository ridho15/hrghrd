<?php

namespace App\Services\HrGroup;

use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class HrGroupClient
{
    public function __construct(
        public readonly string $issuer,
        public readonly string $clientId,
        public readonly string $clientSecret,
        public readonly string $redirectUri,
        public readonly bool $enabled = true
    ) {}

    public static function fromConfig(): ?self
    {
        $enabled = config('services.hrgroup.enabled', env('HRG_ENABLED', false));
        if (!filter_var($enabled, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $issuer = rtrim((string) config('services.hrgroup.issuer', env('HRG_ISSUER', 'http://localhost:8080/realms/hrgroup')), '/');
        if ($issuer === '') {
            return null;
        }

        $clientId = (string) config('services.hrgroup.client_id', env('HRG_CLIENT_ID', 'hrg-hrd'));
        $clientSecret = (string) config('services.hrgroup.client_secret', env('HRG_CLIENT_SECRET', 'hrd_secret_local_2026'));
        $redirectUri = (string) config('services.hrgroup.redirect_uri', env('HRG_REDIRECT_URI', 'http://localhost:8000/auth/hr-group/callback'));

        return new self($issuer, $clientId, $clientSecret, $redirectUri, true);
    }

    public function pointsToLocalhost(bool $includeRedirectUri = true): bool
    {
        if (self::isLocalhostUrl($this->issuer)) {
            return true;
        }

        return $includeRedirectUri && self::isLocalhostUrl($this->redirectUri);
    }

    private static function isLocalhostUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    public static function generateCodeVerifier(): string
    {
        return Str::random(64);
    }

    public static function generateCodeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public static function generateState(): string
    {
        return Str::random(32);
    }

    public function buildAuthorizationUrl(string $state, string $codeChallenge): string
    {
        $params = http_build_query([
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'scope' => 'openid profile email roles',
            'redirect_uri' => $this->redirectUri,
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);

        return "{$this->issuer}/protocol/openid-connect/auth?{$params}";
    }

    public function exchangeCode(string $code, string $codeVerifier): array
    {
        $tokenUrl = "{$this->issuer}/protocol/openid-connect/token";

        $response = Http::asForm()->timeout(15)->post($tokenUrl, [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
            'code_verifier' => $codeVerifier,
        ]);

        if (!$response->successful()) {
            throw new Exception("Gagal menukar kode otorisasi OIDC: {$response->status()} - {$response->body()}");
        }

        return $response->json();
    }

    /**
     * Verifikasi kredensial langsung ke Keycloak (OIDC Direct Grant) untuk Silent Sync.
     *
     * @throws RuntimeException jika akun valid namun belum siap / dinonaktifkan di Keycloak
     */
    public function authenticateWithPassword(string $usernameOrEmail, string $password): ?array
    {
        $tokenUrl = "{$this->issuer}/protocol/openid-connect/token";
        $payload = [
            'grant_type' => 'password',
            'client_id' => $this->clientId,
            'username' => $usernameOrEmail,
            'password' => $password,
            'scope' => 'openid profile email roles',
        ];

        if ($this->clientSecret !== '') {
            $payload['client_secret'] = $this->clientSecret;
        }

        try {
            $response = Http::asForm()->connectTimeout(3)->timeout(8)->post($tokenUrl, $payload);
        } catch (Throwable $e) {
            Log::warning('HR Group Silent Sync: gagal menghubungi server identitas Keycloak.', [
                'issuer' => $this->issuer,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (!$response->successful()) {
            $errorData = $response->json();
            $description = is_array($errorData) ? (string) ($errorData['error_description'] ?? '') : '';

            if ($response->status() === 400 && str_contains(strtolower($description), 'not fully set up')) {
                throw new RuntimeException('Akun HR Group Anda belum menyelesaikan pengaturan kata sandi awal. Silakan login lewat portal Akun HR Group terlebih dahulu.');
            }

            if ($response->status() === 400 && str_contains(strtolower($description), 'account disabled')) {
                throw new RuntimeException('Akun HR Group Anda sedang dinonaktifkan oleh administrator.');
            }

            if ($response->status() >= 500) {
                Log::warning('HR Group Silent Sync: server identitas mengembalikan error.', [
                    'status' => $response->status(),
                ]);
            }

            return null;
        }

        $tokens = $response->json();
        if (!is_array($tokens)) {
            return null;
        }

        $claims = $this->extractClaimsFromTokens($tokens);

        return ($claims['sub'] ?? '') !== '' ? $claims : null;
    }

    public function extractClaimsFromTokens(array $tokens): array
    {
        $accessPayload = $this->parseJwtPayload((string) ($tokens['access_token'] ?? ''));
        $idPayload = $this->parseJwtPayload((string) ($tokens['id_token'] ?? ''));

        return array_merge($idPayload, $accessPayload);
    }

    public function parseJwtPayload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return [];
        }

        $base64 = strtr($parts[1], '-_', '+/');
        $json = base64_decode($base64);

        return json_decode($json, true) ?? [];
    }

    public function buildEndSessionUrl(?string $idTokenHint = null): string
    {
        $params = [
            'client_id' => $this->clientId,
            'post_logout_redirect_uri' => url('/login'),
        ];

        if ($idTokenHint) {
            $params['id_token_hint'] = $idTokenHint;
        }

        return "{$this->issuer}/protocol/openid-connect/logout?" . http_build_query($params);
    }
}
