<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        RateLimiter::for('web-login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', '')));
            return Limit::perMinute(5)->by($email . '|' . $request->ip());
        });

        RateLimiter::for('api-login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', '')));
            return Limit::perMinute(5)->by($email . '|' . $request->ip());
        });

        RateLimiter::for('whatsapp-webhook', function (Request $request) {
            return Limit::perMinute(240)->by((string) $request->ip());
        });
    }
}