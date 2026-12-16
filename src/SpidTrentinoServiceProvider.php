<?php

declare(strict_types=1);

namespace OfflineAgency\SpidLaravelTrentino;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use OfflineAgency\SpidLaravelTrentino\Console\Commands\CheckSpidTransactionLogs;
use OfflineAgency\SpidLaravelTrentino\Console\Commands\NormalizeFiscalCodes;
use OfflineAgency\SpidLaravelTrentino\Console\Commands\PruneSpidTransactionLogs;
use OfflineAgency\SpidLaravelTrentino\Console\Commands\VerifySpidTransactionLogs;
use OfflineAgency\SpidLaravelTrentino\Console\Commands\WriteSpidTransactionLogDigest;
use OfflineAgency\SpidLaravelTrentino\Http\Middleware\EnsureValidSpidToken;
use OfflineAgency\SpidLaravelTrentino\Http\Middleware\RefreshSpidTokenIfNeeded;
use OfflineAgency\SpidLaravelTrentino\LocalSimulator\LocalAacClient;
use OfflineAgency\SpidLaravelTrentino\OpenIdConnect\LaravelOpenIDConnectClient;
use OfflineAgency\SpidLaravelTrentino\Support\RouteThrottle;
use OfflineAgency\SpidLaravelTrentino\Support\SpidLevel;

class SpidTrentinoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/spid-laravel-trentino.php', 'spid-laravel-trentino');

        $this->app->bind(LaravelOpenIDConnectClient::class, fn (): LaravelOpenIDConnectClient => $this->localSimulatorActive()
            ? new LocalAacClient
            : $this->makeClient());
        $this->app->scoped(SpidTrentino::class);
    }

    public function boot(Router $router): void
    {
        // Fails early on a misconfigured level instead of on the first login.
        SpidLevel::required(Config::get('spid-laravel-trentino.required_acr'));

        $router->aliasMiddleware('spid.valid', EnsureValidSpidToken::class);
        $router->aliasMiddleware('spid.refresh', RefreshSpidTokenIfNeeded::class);

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'spid-laravel-trentino');

        $this->registerRateLimiter();

        if (Config::boolean('spid-laravel-trentino.register_routes', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/spid-trentino-auth.php');
        }

        if ($this->localSimulatorActive()) {
            $this->loadRoutesFrom(__DIR__.'/../routes/spid-trentino-local-simulator.php');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/spid-laravel-trentino.php' => $this->app->configPath('spid-laravel-trentino.php'),
            ], 'spid-laravel-trentino-config');

            $this->publishes([
                __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/spid-laravel-trentino'),
            ], 'spid-laravel-trentino-views');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'spid-laravel-trentino-migrations');

            $this->commands([PruneSpidTransactionLogs::class, CheckSpidTransactionLogs::class, VerifySpidTransactionLogs::class, WriteSpidTransactionLogDigest::class, NormalizeFiscalCodes::class]);
        }
    }

    /**
     * Limits each client IP on each SPID route: every request to the login
     * and callback routes writes a transaction log row kept for 24 months.
     * The limiter is always registered (unlimited when throttle is null), so
     * routes carrying the middleware keep working when the limit is turned
     * off, including cached routes and routes the application registers.
     */
    private function registerRateLimiter(): void
    {
        $throttle = RouteThrottle::parse(Config::get('spid-laravel-trentino.throttle'));

        RateLimiter::for(RouteThrottle::LIMITER, function (Request $request) use ($throttle): Limit {
            if ($throttle === null) {
                return Limit::none();
            }

            [$max, $decayMinutes] = $throttle;

            return Limit::perMinutes($decayMinutes, $max)->by($request->route()?->getName().'|'.$request->ip());
        });
    }

    /**
     * The local AAC simulator runs only when local_simulator.enabled is true
     * and the environment is in local_simulator.environments, and never in
     * production even if that list includes it.
     */
    private function localSimulatorActive(): bool
    {
        if (! filter_var(Config::get('spid-laravel-trentino.local_simulator.enabled'), FILTER_VALIDATE_BOOL)
            || $this->app->environment('production')) {
            return false;
        }

        $environments = Config::get('spid-laravel-trentino.local_simulator.environments', ['local']);
        $environments = is_array($environments) ? array_values(array_filter($environments, is_string(...))) : [];

        return $environments !== [] && $this->app->environment($environments);
    }

    private function makeClient(): LaravelOpenIDConnectClient
    {
        $secret = Config::get('spid-laravel-trentino.client_secret');
        $cacheTtl = Config::get('spid-laravel-trentino.cache_ttl');
        $redirectUri = Config::get('spid-laravel-trentino.redirect_uri');
        $scopes = preg_split('/\s+/', Config::string('spid-laravel-trentino.scopes'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $client = new LaravelOpenIDConnectClient(
            Config::string('spid-laravel-trentino.provider_url'),
            Config::string('spid-laravel-trentino.client_id'),
            is_string($secret) && $secret !== '' ? $secret : null,
            is_numeric($cacheTtl) ? (int) $cacheTtl : 3600,
            filter_var(Config::get('spid-laravel-trentino.session_fallback'), FILTER_VALIDATE_BOOL),
        );

        $client->setRedirectURL(is_string($redirectUri) && $redirectUri !== ''
            ? $redirectUri
            : URL::to(Config::string('spid-laravel-trentino.routes.callback')));
        // "openid" is always added by the client.
        $client->addScope(array_values(array_diff($scopes, ['openid'])));
        $client->setCodeChallengeMethod('S256');

        $requiredLevel = SpidLevel::required(Config::get('spid-laravel-trentino.required_acr'));

        if ($requiredLevel !== null) {
            $client->addAuthParam(['acr_values' => SpidLevel::uri($requiredLevel)]);
        }

        return $client;
    }
}
