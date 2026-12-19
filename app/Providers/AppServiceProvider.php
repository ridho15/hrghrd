<?php

namespace App\Providers;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Position;
use App\Models\User;
use App\Services\HrGroup\KeycloakSyncService;
use App\Services\TimeTrackingSyncService;
use App\Support\LoginRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login-web', function (Request $request): Limit {
            return Limit::perMinute(LoginRateLimiter::IP_MAX_ATTEMPTS)->by('ip:' . ($request->ip() ?: 'unknown'));
        });

        RateLimiter::for('login-api', function (Request $request): Limit {
            return Limit::perMinute(LoginRateLimiter::IP_MAX_ATTEMPTS)->by('ip:' . ($request->ip() ?: 'unknown'));
        });

        User::saved(function (User $user): void {
            app(TimeTrackingSyncService::class)->syncUser($user);

            if ($user->wasChanged('password') && $user->hrGroupLink) {
                $user->hrGroupLink()->update(['password_synced_at' => null]);
            }
            app(KeycloakSyncService::class)->syncUser($user);
        });

        User::deleted(function (User $user): void {
            app(TimeTrackingSyncService::class)->deactivateDeletedUser($user);
            app(KeycloakSyncService::class)->deactivateDeletedUser($user);
        });

        Position::saved(function (Position $position): void {
            if ($position->wasChanged('uses_pc')) {
                app(TimeTrackingSyncService::class)->syncPositionUsers($position);
            }
        });

        Brand::saved(function (Brand $brand): void {
            app(KeycloakSyncService::class)->syncBrand($brand);
        });

        Branch::saved(function (Branch $branch): void {
            app(TimeTrackingSyncService::class)->syncBranch($branch);
            app(KeycloakSyncService::class)->syncBranch($branch);
        });
    }
}
