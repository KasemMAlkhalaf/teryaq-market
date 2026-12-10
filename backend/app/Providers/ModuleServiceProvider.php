<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the business modules (app/Modules/*) into the app. Each module may
 * ship routes/api.php; they are mounted under /api/v1 with the `api`
 * middleware group, so modules don't know about versioning.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->configureRateLimits();

        foreach (glob(app_path('Modules/*/routes/api.php')) ?: [] as $file) {
            Route::prefix('api/v1')->middleware('api')->group($file);
        }
    }

    private function configureRateLimits(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));
        // Login/registration: per IP, and per phone so one number can't be
        // brute-forced from many IPs.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by('ip:'.$request->ip()),
            Limit::perMinute(5)->by('phone:'.(string) $request->input('phone')),
        ]);
        // Placing orders: generous for retries, tight against scripted abuse.
        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(10)->by('checkout:'.($request->user()?->id ?: $request->ip())));
        // Autocomplete fires on every keystroke.
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(90)->by('search:'.$request->ip()));
        // Sending and checking SMS codes for the signed-in user. The code
        // service adds its own per-number cooldown and hourly cap.
        // Sending is counted apart from checking, so typos while entering
        // a code don't block asking for a new one (and the other way round).
        RateLimiter::for('otp', function (Request $request) {
            $action = $request->routeIs('*.phone.send') ? 'send' : 'verify';

            return [
                Limit::perMinute($action === 'send' ? 3 : 10)->by("otp-$action:".($request->user()?->id ?: $request->ip())),
                Limit::perMinute(30)->by('otp-ip:'.$request->ip()),
            ];
        });
    }
}
