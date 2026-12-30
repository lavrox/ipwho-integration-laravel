<?php

declare(strict_types=1);

namespace Ipwho\Laravel;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Ipwho\Laravel\Http\Middleware\AllowCountries;
use Ipwho\Laravel\Http\Middleware\BlockCountries;
use Ipwho\Laravel\Http\Middleware\LookupVisitor;

final class IpwhoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ipwho.php', 'ipwho');
        $this->app->singleton(Ipwho::class);
    }

    public function boot(Router $router): void
    {
        $this->publishes([__DIR__.'/../config/ipwho.php' => $this->app->configPath('ipwho.php')], 'ipwho-config');

        $router->aliasMiddleware('ipwho', LookupVisitor::class);
        $router->aliasMiddleware('ipwho.block', BlockCountries::class);
        $router->aliasMiddleware('ipwho.allow', AllowCountries::class);

        Request::macro('ipwho', function (): ?IpInfo {
            /** @var Request $this */
            $visitor = $this->attributes->get('ipwho');

            return $visitor instanceof IpInfo ? $visitor : null;
        });

        // Telescope records the headers of outgoing requests; keep the key out of it.
        if (class_exists(\Laravel\Telescope\Telescope::class)) {
            \Laravel\Telescope\Telescope::hideRequestHeaders(['x-api-key']);
        }
    }
}
