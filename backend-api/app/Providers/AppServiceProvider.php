<?php

namespace App\Providers;

use Illuminate\Auth\RequestGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Guard;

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
        Auth::extend('dashboard-read-only', function ($app) {
            $guard = new RequestGuard(new Guard($app['auth'], config('sanctum.expiration'), null, false), $app['request']);
            $app->refresh('request', $guard, 'setRequest');

            return $guard;
        });
        // Configuration is available here (not yet during console middleware setup).
        TrustProxies::at(config('signing.trusted_proxies', []));
        $this->registerSecurityLimiters();
        foreach (['signing-public' => 60, 'signing-otp' => 5, 'signing-verify' => 15] as $name => $max) {
            RateLimiter::for($name, fn (Request $request) => [
                Limit::perMinute($max)->by($name.'|'.$request->ip()),
                Limit::perMinute($max)->by($name.'|'.hash('sha256', (string) ($request->route('token') ?? $request->user()?->id))),
            ]);
        }
    }

    private function registerSecurityLimiters(): void
    {
        $limits = config('security.limits');
        foreach ([
            'login' => ['login_ip', 1],
            'register' => ['register_ip', 10],
            'google-redirect' => ['google_redirect_ip', 1],
            'google-callback' => ['google_callback_ip', 1],
            'google-exchange' => ['google_exchange_ip', 1],
        ] as $name => [$key, $minutes]) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute(max(1, $limits[$key]), $minutes)->by($request->ip()));
        }

        foreach (['forgot' => 10, 'resend' => 5, 'reset' => 10] as $name => $minutes) {
            RateLimiter::for($name.'-auth', function (Request $request) use ($limits, $name, $minutes): array {
                $email = $request->input('email');
                $emailKey = hash_hmac('sha256', is_string($email) ? mb_strtolower(trim($email)) : '', config('app.key'));

                return [
                    Limit::perMinute(max(1, $limits[$name.'_ip']), $minutes)->by('ip:'.$request->ip()),
                    Limit::perMinute(max(1, $limits[$name.'_email']), $minutes)->by('email:'.$emailKey),
                ];
            });
        }

        foreach (['authenticated-api' => 'api_user', 'bulk-rooms' => 'bulk_user', 'private-export' => 'export_user'] as $name => $key) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute(max(1, $limits[$key]))->by((string) $request->user()->getAuthIdentifier()));
        }
    }
}
