<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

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
        // Enforce server-side sliding inactivity timeout (default: 30 minutes)
        Sanctum::authenticateAccessTokensUsing(static function ($accessToken, bool $isValid): bool {
            if (! $isValid) {
                return false;
            }

            if (! $accessToken instanceof PersonalAccessToken) {
                return true;
            }

            $inactivityMinutes = (int) config('sanctum.inactivity_timeout', 30);
            if ($inactivityMinutes <= 0) {
                return true;
            }

            $lastActivity = $accessToken->last_used_at ?? $accessToken->created_at;
            if ($lastActivity && $lastActivity->lte(now()->subMinutes($inactivityMinutes))) {
                $accessToken->delete();

                if (app()->bound('request')) {
                    request()->attributes->set('token_expired_inactivity', true);
                }

                return false;
            }

            return true;
        });
    }
}
