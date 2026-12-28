<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if ($user) {
            // Flag di-set saat reset dan saat login dengan password default lama;
            // tidak ada bcrypt di setiap request.
            if ($user->must_change_password) {
                // API (aplikasi HP): token hanya boleh dipakai untuk ganti password / logout.
                if ($request->is('api/*')) {
                    if ($request->is('api/v1/auth/password', 'api/v1/auth/logout', 'api/v1/auth/me')) {
                        return $next($request);
                    }

                    return response()->json([
                        'success' => false,
                        'password_change_required' => true,
                        'message' => 'Kata sandi wajib diganti terlebih dahulu.',
                    ], 403);
                }

                if (
                    $request->is('logout') ||
                    $request->routeIs('logout') ||
                    $request->is('password/force-change') ||
                    $request->routeIs('password.force_change') ||
                    $request->routeIs('password.force_change.update') ||
                    $request->routeIs('password.update')
                ) {
                    return $next($request);
                }

                return redirect()->route('password.force_change')
                    ->with('warning', 'Kata sandi akun Anda masih menggunakan kata sandi default/reset. Demi keamanan, Anda wajib membuat kata sandi baru terlebih dahulu.');
            }
        }

        return $next($request);
    }
}
