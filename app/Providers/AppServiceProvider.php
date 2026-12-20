<?php

namespace App\Providers;

use App\Contracts\WhatsAppProviderInterface;
use App\Database\PostgresConnection;
use App\Enums\WhatsAppProvider;
use App\Services\WhatsApp\EvolutionApiProvider;
use App\Services\WhatsApp\FakeWhatsAppProvider;
use App\Support\ApiDocumentation;
use App\Tenancy\TenantContext;
use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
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
        // Keep the UTC offset when writing dates to timestamptz columns (#37).
        Connection::resolverFor('pgsql', fn ($pdo, $database, $prefix, $config) => new PostgresConnection($pdo, $database, $prefix, $config));

        // The condominium of the panel request (#45); a queued job starts clean.
        $this->app->scoped(TenantContext::class);

        // Singleton so a FakeWhatsAppProvider keeps what it recorded across
        // the jobs of one request or test.
        $this->app->singleton(WhatsAppProviderInterface::class, function ($app) {
            $provider = WhatsAppProvider::tryFrom(config('whatsapp.provider'));

            return match ($provider) {
                WhatsAppProvider::EVOLUTION => new EvolutionApiProvider,
                WhatsAppProvider::FAKE => new FakeWhatsAppProvider,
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

        // OpenAPI docs (#26): Scramble is a dev dependency.
        if (class_exists(Scramble::class)) {
            ApiDocumentation::register();
        }
    }

    /**
     * Rate limiters (#46). `api` is applied to every API route by
     * `throttleApi()` in bootstrap/app.php; `login`, `refresh` and `whatsapp-webhook`
     * are attached to their routes.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            // Authenticated requests are limited per user (#83): the panel fires
            // several requests per screen, and 60/min gave 429 on fast navigation.
            // Unauthenticated ones keep the per-IP cap.
            $user = $request->user();

            return $user
                ? Limit::perMinute(300)->by('api-user:'.$user->id)
                : Limit::perMinute(60)->by('api-ip:'.$request->ip());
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

        RateLimiter::for('refresh', function (Request $request) {
            // The panel refreshes about once per TTL per tab; 20/min per IP leaves
            // room for several tabs and syndics behind the same NAT (#21).
            return Limit::perMinute(20)->by('refresh:'.$request->ip());
        });

        RateLimiter::for('whatsapp-webhook', function (Request $request) {
            // 120/min per instance (= per condominium). No per-IP cap: Evolution delivers every
            // instance's events (including the bot's own replies and group chats) from the same
            // IP, so a per-IP cap would let one busy condominium drop messages for all others.
            return Limit::perMinute(120)->by('webhook:'.$request->route('instance').'|'.$request->ip());
        });
    }
}
