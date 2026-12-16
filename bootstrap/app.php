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
        $middleware->trustProxies(at: '*');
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
