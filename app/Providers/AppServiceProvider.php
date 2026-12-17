<?php

namespace App\Providers;

use App\Models\Branch;
use App\Models\Position;
use App\Models\User;
use App\Services\TimeTrackingSyncService;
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
        User::saved(function (User $user): void {
            app(TimeTrackingSyncService::class)->syncUser($user);
        });

        User::deleted(function (User $user): void {
            app(TimeTrackingSyncService::class)->deactivateDeletedUser($user);
        });

        Position::saved(function (Position $position): void {
            if ($position->wasChanged('uses_pc')) {
                app(TimeTrackingSyncService::class)->syncPositionUsers($position);
            }
        });

        Branch::saved(function (Branch $branch): void {
            app(TimeTrackingSyncService::class)->syncBranch($branch);
        });
    }
}
