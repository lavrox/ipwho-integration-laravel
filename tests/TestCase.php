<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Tests;

use Closure;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Ipwho\Laravel\IpwhoServiceProvider;

/** A real Laravel app, with a stand-in for the API. No key, no network. */
abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    /** @var list<ClientRequest> The calls made to the API. */
    protected array $calls = [];

    /** @var Closure|null fn (ClientRequest $request, int $number): response */
    protected ?Closure $reply = null;

    protected function getPackageProviders($app): array
    {
        return [IpwhoServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('ipwho.key', 'test-key');
        // A store that serialises and is shared between requests, as under PHP-FPM.
        $app['config']->set('cache.default', 'file');
        $app['config']->set('app.debug', false);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        TrustProxies::at('127.0.0.1');
        Http::preventStrayRequests();
        Http::fake(['api.ipwho.org/*' => function (ClientRequest $request) {
            $this->calls[] = $request;

            return $this->reply !== null
                ? ($this->reply)($request, count($this->calls))
                : Http::response($this->germany());
        }]);
    }

    protected function tearDown(): void
    {
        TrustProxies::flushState();

        parent::tearDown();
    }

    protected function defineRoutes($router): void
    {
        $show = fn (Request $request) => response()->json($request->ipwho());

        $router->get('/', $show)->middleware('ipwho');
        $router->get('/health', $show)->middleware('ipwho');
    }

    /** A reply captured from GET /ip/91.0.0.1?get=geoLocation,timezone,currency,security */
    protected function germany(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/reply-91.0.0.1.json'), true);
    }

    protected function visit(?string $ip, string $path = '/'): TestResponse
    {
        return $this->get($path, $ip === null ? [] : ['X-Forwarded-For' => $ip]);
    }
}
