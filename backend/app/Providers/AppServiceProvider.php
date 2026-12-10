<?php

namespace App\Providers;

use App\Modules\Notifications\Sms\ArraySmsSender;
use App\Modules\Notifications\Sms\LogSmsSender;
use App\Modules\Notifications\Sms\SmsSender;
use App\Modules\Search\PendingSearchSync;
use App\Shared\Audit\Audit;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Audit::class);
        $this->app->singleton(PendingSearchSync::class);

        // Adapters for services we don't have a provider for yet (ADR-8).
        $this->app->singleton(SmsSender::class, fn () => match (config('services.sms.driver')) {
            'log' => new LogSmsSender,
            'array' => new ArraySmsSender,
            default => throw new InvalidArgumentException('Unknown SMS_DRIVER ['.config('services.sms.driver').'].'),
        });
    }

    public function boot(): void
    {
        // Changed products are re-indexed for search once, after the response.
        PendingSearchSync::listen();
        $this->app->terminating(fn () => $this->app->make(PendingSearchSync::class)->flush());
    }
}
