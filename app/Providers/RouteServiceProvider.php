<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     */
    protected function configureRateLimiting(): void
    {
        // Per employee when a token is sent (phones on a shared site Wi-Fi no
        // longer share one budget), else per device id, else per IP.
        // 429 answers carry Retry-After; the mobile app waits for it.
        RateLimiter::for('api', function (Request $request) {
            $limits = config('inventory.rate_limits');
            $user = $request->bearerToken() ? Auth::guard('sanctum')->user() : null;
            if ($user) {
                return Limit::perMinute($limits['per_user'])->by('usr:' . $user->getKey());
            }
            $device = (string) $request->header('X-Device-Id', '');
            if ($device !== '') {
                return Limit::perMinute($limits['per_device'])->by('dev:' . sha1($device) . '|' . $request->ip());
            }
            return Limit::perMinute($limits['per_ip'])->by('ip:' . $request->ip());
        });

        // Password guessing: per account name and per IP.
        RateLimiter::for('login', function (Request $request) {
            $limits = config('inventory.rate_limits');
            return [
                Limit::perMinute($limits['login_per_user'])->by('login:' . mb_strtolower((string) $request->input('usr_nom')) . '|' . $request->ip()),
                Limit::perMinute($limits['login_per_ip'])->by('login-ip:' . $request->ip()),
            ];
        });
    }
}
