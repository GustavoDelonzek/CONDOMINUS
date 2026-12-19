<?php

namespace App\Providers;

use App\Contracts\WhatsAppProviderInterface;
use App\Enums\WhatsAppProvider;
use App\Services\WhatsApp\EvolutionApiProvider;
use App\Services\WhatsApp\ZApiProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(WhatsAppProviderInterface::class, function ($app) {
            $provider = WhatsAppProvider::tryFrom(config('whatsapp.provider'));

            return match ($provider) {
                WhatsAppProvider::ZAPI => new ZApiProvider,
                WhatsAppProvider::EVOLUTION => new EvolutionApiProvider,
                default => new EvolutionApiProvider,
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Rate limiters (#46). `api` is applied to every API route by
     * `throttleApi()` in bootstrap/app.php; `login` and `whatsapp-webhook`
     * are attached to their routes.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('login', function (Request $request) {
            // `email` may be any JSON type here (validation runs later), so only
            // use it when it is a string to avoid an "Array to string" 500.
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower($email) : '';

            return [
                Limit::perMinute(5)->by('login:'.$email.'|'.$request->ip()),
                Limit::perMinute(20)->by('login-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('whatsapp-webhook', function (Request $request) {
            return [
                Limit::perMinute(300)->by('webhook:'.$request->route('instance').'|'.$request->ip()),
                // Per-IP cap across all instances. Note: Evolution delivers every instance's
                // events from the same IP, so this is effectively a global cap (fine at TCC scale).
                Limit::perMinute(120)->by('webhook-ip:'.$request->ip()),
            ];
        });
    }
}
