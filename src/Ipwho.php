<?php

declare(strict_types=1);

namespace Ipwho\Laravel;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Ipwho\Laravel\Events\LookupFailed;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** The entry point: reads the config, holds your hooks and answers for a request. */
class Ipwho
{
    private ?Closure $getIp = null;

    private ?Closure $skip = null;

    private ?Closure $refuse = null;

    private ?LookupClient $client = null;

    public function __construct(private readonly Application $app) {}

    /** @param Closure(Request): ?string $callback Where the visitor's address comes from. */
    public function getIpUsing(Closure $callback): void
    {
        $this->getIp = $callback;
    }

    /** @param Closure(Request): bool $callback Return true to make no lookup. */
    public function skipWhen(Closure $callback): void
    {
        $this->skip = $callback;
    }

    /**
     * @param  Closure(Request, IpInfo, int): mixed  $callback  Your own response to a refused
     *                                                          visitor. Return null for the default one.
     */
    public function refuseUsing(Closure $callback): void
    {
        $this->refuse = $callback;
    }

    /**
     * Looks up the request's visitor. A lookup never fails the request. Wrong
     * settings, and errors thrown by your own hooks, are not caught.
     */
    public function resolve(Request $request): IpInfo
    {
        $client = $this->client();

        if ($this->skip !== null && ($this->skip)($request)) {
            return new IpInfo(error: 'skipped');
        }

        $address = $this->getIp !== null ? ($this->getIp)($request) : $request->ip();
        $ip = IpAddress::publicAddress(is_string($address) ? $address : null);

        if ($ip === null) {
            // A forwarded request with no public address usually means a proxy
            // setting is wrong, and then no visitor's country is ever known.
            if ($request->headers->has('X-Forwarded-For')) {
                $client->warnNoPublicIp();
            }

            return new IpInfo(error: 'no_public_ip');
        }

        return $client->find($ip);
    }

    /** The response to a refused visitor. */
    public function refusal(Request $request, IpInfo $visitor, int $status): Response
    {
        $result = $this->refuse === null ? null : ($this->refuse)($request, $visitor, $status);

        // A hook that returns nothing still refuses.
        $response = $result === null || is_bool($result)
            ? new \Illuminate\Http\Response(
                'Sorry, this is not available in your country.',
                $status,
                ['Content-Type' => 'text/plain; charset=UTF-8'],
            )
            : Router::toResponse($request, $result);

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function client(): LookupClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $config = (array) $this->app->make('config')->get('ipwho');

        $key = $config['key'] ?? null;
        $key = is_string($key) ? trim($key) : '';

        if ($key === '') {
            throw new InvalidArgumentException('ipwho: set IPWHO_API_KEY (config "ipwho.key"). Free key: https://www.ipwho.org/free-plan');
        }

        // The message must not repeat the key.
        if (preg_match('/^[\x21-\x7e]+$/D', $key) !== 1) {
            throw new InvalidArgumentException('ipwho: the API key has a space or control character in it');
        }

        $timeout = $config['timeout'] ?? null;

        if (! (is_int($timeout) || is_float($timeout)) || ! ($timeout > 0 && $timeout <= 60)) {
            throw new InvalidArgumentException('ipwho: timeout must be a number of seconds, more than 0 and at most 60');
        }

        foreach (['cache_ttl' => 0, 'max_entries' => 1] as $name => $least) {
            if (! is_int($config[$name] ?? null) || $config[$name] < $least) {
                throw new InvalidArgumentException("ipwho: {$name} must be a whole number of at least {$least}");
            }
        }

        Countries::unknown($config['unknown'] ?? null, 'ipwho');
        Countries::status($config['status'] ?? null, 'ipwho');

        // A store name that does not exist fails here, loudly.
        $store = new CacheStore(
            $this->app->make('cache')->store($config['cache_store'] ?? null),
            fn () => $this->report('cache_error', null, 'ipwho: the cache or its lock store is not working; lookups are still made'),
        );

        return $this->client = new LookupClient(
            $key,
            $this->transport(),
            $store,
            (float) $timeout,
            $config['cache_ttl'],
            $config['max_entries'],
            fn (string $code, ?int $status, string $message) => $this->report($code, $status, $message),
            static fn (): float => (float) Carbon::now()->format('U.u'),
            static function (int $microseconds): void {
                usleep($microseconds);
            },
        );
    }

    /** Laravel's HTTP client, so Http::fake() and your proxy settings apply. */
    private function transport(): Closure
    {
        return static function (string $url, #[SensitiveParameter] array $headers, float $timeout): array {
            $response = Http::withHeaders($headers)
                // A redirect is refused so the key can't be sent anywhere else.
                ->withoutRedirecting()
                // Both are limits in seconds; `timeout` covers connecting and the body.
                ->connectTimeout($timeout)
                ->timeout($timeout)
                ->get($url);

            return [$response->status(), $response->body()];
        };
    }

    private function report(string $code, ?int $status, string $message): void
    {
        // Neither a broken log nor a failing listener may break the request.
        try {
            if ($this->app->make('config')->get('ipwho.log', true)) {
                $this->app->make('log')->warning($message);
            }
        } catch (Throwable) {
        }

        try {
            $this->app->make('events')->dispatch(new LookupFailed($code, $status, $message));
        } catch (Throwable) {
        }
    }
}
