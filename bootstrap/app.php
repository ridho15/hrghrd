<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Hanya reverse proxy kita yang dipercaya untuk X-Forwarded-For. Dulu '*', sehingga
        // siapa pun yang memanggil port aplikasi langsung bisa memalsukan IP (lolos cek WiFi
        // kantor dan rate limit). Default: jaringan privat/docker. Atur TRUSTED_PROXIES bila
        // proxy berada di alamat lain (pisahkan dengan koma, boleh CIDR).
        $trusted = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16')))));
        $middleware->trustProxies(at: $trusted === ['*'] ? '*' : $trusted);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->alias([
            'active' => \App\Http\Middleware\ActiveUser::class,
            'must.change.password' => \App\Http\Middleware\EnsurePasswordChanged::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Penolakan aturan bisnis (abort 422 dengan pesan) di halaman web: tampilkan pesannya,
        // bukan halaman bawaan "Oops! An Error Occurred". Form kembali ke halaman asal dengan isian utuh.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() !== 422 || $request->is('api/*') || $request->expectsJson()) {
                return null;
            }
            $message = trim($e->getMessage()) !== '' ? $e->getMessage() : 'Data yang dikirim belum sesuai. Periksa kembali isian lalu coba lagi.';
            // Hanya kembali ke form bila browser mengirim alamat asal dari aplikasi ini sendiri.
            $previous = (string) $request->headers->get('referer', '');
            $sameApp = $previous !== '' && str_starts_with($previous, $request->getSchemeAndHttpHost() . '/');
            if (! $request->isMethod('GET') && $sameApp && $previous !== $request->fullUrl()) {
                return redirect()->to($previous)->withInput($request->except(['password', 'password_confirmation', 'current_password', 'selfie', 'photo', 'video', 'file']))->with('error', $message);
            }

            return response()->view('errors.422', ['message' => $message], 422);
        });

        $exceptions->render(function (\Throwable $e, Request $request) {
            if (
                $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $e instanceof \Illuminate\Validation\ValidationException
                || $e instanceof \Illuminate\Auth\AuthenticationException
            ) {
                return null;
            }

            if (config('app.debug')) {
                return null;
            }

            $referenceCode = 'HRIS-ERR-' . strtoupper(bin2hex(random_bytes(2)));
            \Illuminate\Support\Facades\Log::error("[{$referenceCode}] Unhandled exception", [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'url' => $request->fullUrl(),
                'user_id' => $request->user()?->id,
            ]);

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Layanan sedang mengalami kendala sementara. Tunggu sebentar lalu coba lagi.',
                    'reference_code' => $referenceCode,
                ], 500);
            }

            return response()->view('errors.500', ['referenceCode' => $referenceCode], 500);
        });
    })->create();
