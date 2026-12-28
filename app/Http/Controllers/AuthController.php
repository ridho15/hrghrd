<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\ForcePasswordUpdateRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\PasswordUpdateRequest;
use App\Models\User;
use App\Services\HrGroup\AccountResolver;
use App\Services\HrGroup\HrGroupClient;
use App\Services\HrGroup\KeycloakSyncService;
use App\Support\Audit;
use App\Support\LoginRateLimiter;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function loginForm()
    {
        return view('login');
    }

    public function login(LoginRequest $request, AccountResolver $resolver, KeycloakSyncService $syncService)
    {
        $data = $request->validated();
        $input = trim((string) ($data['login'] ?? $data['email'] ?? ''));
        $password = (string) $data['password'];
        $rateLimitedUser = LoginRateLimiter::ensureWithinLimits($request, 'web', $input);

        if (!$this->attemptLocalLogin($input, $password)) {
            try {
                $user = $this->attemptSilentKeycloakLogin($input, $password, $resolver);
            } catch (Exception $e) {
                LoginRateLimiter::hit($request, 'web', $input, $rateLimitedUser);

                return back()->withInput($request->only('login', 'email'))
                    ->withErrors([
                        'login' => $e->getMessage(),
                        'email' => $e->getMessage(),
                    ]);
            }

            if (!$user) {
                LoginRateLimiter::hit($request, 'web', $input, $rateLimitedUser);

                return back()->withInput($request->only('login', 'email'))
                    ->withErrors([
                        'login' => 'Username/email atau kata sandi salah, atau akun tidak aktif.',
                        'email' => 'Username/email atau kata sandi salah, atau akun tidak aktif.',
                    ]);
            }

            Auth::login($user);
            LoginRateLimiter::clearOnSuccess($request, 'web', $user, $input);
        } else {
            // Silent Credential Sync: pastikan password HRD yang valid tersinkron diam-diam ke Keycloak
            $loggedUser = Auth::user();
            if ($loggedUser instanceof User) {
                LoginRateLimiter::clearOnSuccess($request, 'web', $loggedUser, $input);
            }
            if (
                $loggedUser instanceof User
                && ! $loggedUser->isCandidate()
                && (! $loggedUser->hrGroupLink || ! $loggedUser->hrGroupLink->password_synced_at)
            ) {
                $syncService->syncCredentials($loggedUser, $password);
            }
        }

        $request->session()->regenerate();

        $user = Auth::user();
        if ($user && ! $user->must_change_password && Hash::check('12345678', $user->password)) {
            $user->forceFill(['must_change_password' => true])->save();
        }
        $requiresPasswordChange = $user && $user->must_change_password;
        $redirectUrl = $requiresPasswordChange ? route('password.force_change') : route('home');

        $existingCookie = (string) $request->cookie('hrd_device');
        $deviceToken = $existingCookie !== '' ? $existingCookie : trim((string) ($data['device_token'] ?? ''));

        if ($deviceToken === '') {
            $deviceToken = Str::random(48);
        }

        if ($existingCookie !== $deviceToken) {
            return redirect($redirectUrl)->cookie('hrd_device', $deviceToken, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'Lax');
        }

        return redirect($redirectUrl);
    }

    private function attemptLocalLogin(string $input, string $password): bool
    {
        $loginField = filter_var($input, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        if (Auth::attempt([$loginField => $input, 'password' => $password, 'active' => 1])) {
            return true;
        }

        $altField = $loginField === 'email' ? 'username' : 'email';

        return Auth::attempt([$altField => $input, 'password' => $password, 'active' => 1]);
    }

    /**
     * Option B Silent Sync: bila login lokal tidak cocok, verifikasi kredensial ke Keycloak
     * lalu tautkan/buat akun lokal secara otomatis tanpa menampilkan tombol SSO.
     */
    private function attemptSilentKeycloakLogin(string $input, string $password, AccountResolver $resolver): ?User
    {
        $client = HrGroupClient::fromConfig();
        if (!$client) {
            return null;
        }

        if (app()->isProduction() && $client->pointsToLocalhost(false)) {
            Log::warning('HR Group Silent Sync dilewati: HRG_ISSUER masih mengarah ke localhost di produksi.');

            return null;
        }

        $claims = $client->authenticateWithPassword($input, $password);
        if (!$claims) {
            return null;
        }

        $user = $resolver->resolve($claims);

        // Sinkronkan hash kata sandi lokal agar login berikutnya cepat dan tetap tahan gangguan jaringan
        if (!Hash::check($password, $user->password)) {
            $user->forceFill([
                'password' => Hash::make($password),
                'must_change_password' => false,
            ])->save();
        }

        return $user;
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function forceChangePasswordView()
    {
        $user = auth()->user();
        $requiresPasswordChange = $user && $user->must_change_password;

        if (! $requiresPasswordChange) {
            return redirect()->route('home');
        }

        return view('password-force-change', compact('user'));
    }

    public function forceChangePasswordUpdate(ForcePasswordUpdateRequest $request, KeycloakSyncService $syncService)
    {
        $user = auth()->user();
        $plainPassword = (string) $request->input('password');
        $user->update([
            'password' => Hash::make($plainPassword),
            'must_change_password' => false,
        ]);
        $user->revokeAllAccess($request->session()->getId());
        $syncService->syncCredentials($user, $plainPassword);

        Audit::record('user', $user->id, 'force_password_change', 'Karyawan ' . $user->name . ' berhasil memperbarui kata sandi wajib ganti pertama kali.');

        return redirect()->route('home')->with('ok', 'Kata sandi Anda berhasil diperbarui. Selamat datang di sistem HRG HRD!');
    }

    public function updatePassword(PasswordUpdateRequest $request, KeycloakSyncService $syncService)
    {
        $data = $request->validated();
        $targetId = (int) ($data['target_user_id'] ?? auth()->id());
        $user = User::findOrFail($targetId);
        $plainPassword = (string) $data['password'];

        $user->update([
            'password' => Hash::make($plainPassword),
            'must_change_password' => false,
        ]);
        $user->revokeAllAccess($user->id === auth()->id() ? $request->session()->getId() : null);
        $syncService->syncCredentials($user, $plainPassword);

        Audit::record('user', $user->id, 'password_change', 'Kata sandi berhasil diperbarui oleh ' . auth()->user()->name);

        return back()->with('ok', 'Kata sandi berhasil diperbarui.');
    }
}
