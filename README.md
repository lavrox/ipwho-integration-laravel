# ipwho/laravel

IP geolocation middleware for [Laravel](https://laravel.com), using the [IPWho.org](https://www.ipwho.org) IP geolocation API. Add one middleware and each request carries the visitor's country, currency, time zone and VPN and Tor flags. Block or allow countries with one more.

Tested in CI on Laravel 12 with PHP 8.2 and Laravel 13 with PHP 8.5. It needs nothing beyond Laravel, Guzzle and PHP's curl extension.

## Install

```bash
composer require ipwho/laravel
```

Until the first release, install from GitHub:

```bash
composer config repositories.ipwho-laravel vcs https://github.com/lavrox/ipwho-integration-laravel
composer require ipwho/laravel:dev-main
```

Laravel discovers the package; there is nothing to register.

## Set up

Get an API key from the [free plan](https://www.ipwho.org/free-plan) (2,000 lookups a day, no card), and put it in `.env`, on your server only:

```bash
IPWHO_API_KEY=your-key
```

If you cache your config, the key must be set when `php artisan config:cache` runs.

## Use

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('ipwho')->group(function () {     // makes $request->ipwho() work
    Route::get('/', function (Request $request) {
        $visitor = $request->ipwho();

        return [
            'countryCode' => $visitor->countryCode,
            'currency' => $visitor->currency,
            'timezone' => $visitor->timezone,
            'isVpn' => $visitor->isVpn,
        ];
    });

    Route::get('/shop', fn () => 'Shop')->middleware('ipwho.block:AQ');
    Route::get('/members', fn () => 'Members')->middleware('ipwho.allow:AU,NZ');
});
```

For the whole app, in `bootstrap/app.php`:

```php
use Illuminate\Foundation\Configuration\Middleware;
use Ipwho\Laravel\Http\Middleware\BlockCountries;
use Ipwho\Laravel\Http\Middleware\LookupVisitor;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->append([
        LookupVisitor::class,
        BlockCountries::using(['AQ']),   // leave this out if you block nothing app-wide
    ]);
})
```

Use `append`, so that Laravel has worked out the visitor's address first. Files your web server serves itself never reach Laravel: no lookups, and no country rules.

## What `$request->ipwho()` holds

For the address `91.0.0.1`:

| Property | Example | |
| --- | --- | --- |
| `ip` | `"91.0.0.1"` | The public address that was looked up. |
| `countryCode` | `"DE"` | Two-letter country code. |
| `country` | `"Germany"` | |
| `isEU` | `true` | Is the country in the EU. |
| `currency` | `"EUR"` | The currency of the country. |
| `timezone` | `"Europe/Berlin"` | IANA time zone name. |
| `isVpn` | `false` | VPN flag. |
| `isTor` | `false` | Tor flag. |
| `data` | `['geoLocation' => …, 'timezone' => …, 'currency' => …, 'security' => …]` | The API's reply, with its own key names (for example `postal_Code`). |
| `error` | `null` | Why there is no answer, if there is none. |

Any property can be `null`. `region` and `city` often are. Location from an IP address is an estimate, and a visitor using a VPN can appear to be in another country. The VPN and Tor flags are basic signals, not a fraud check.

`$request->ipwho()` is `null` on a route without the middleware.

## Block or allow countries

```php
use Ipwho\Laravel\Http\Middleware\AllowCountries;

->middleware('ipwho.block:AQ')                                       // 403 for these
->middleware('ipwho.block:AQ,status=451')                            // your own status
->middleware(AllowCountries::using(['AU'], unknown: 'block'))        // only these
```

`using()` checks the codes when your routes load; the string form checks them on the first visit. For your own response, in a service provider's `boot()`:

```php
use Illuminate\Http\Request;
use Ipwho\Laravel\Facades\Ipwho;
use Ipwho\Laravel\IpInfo;

Ipwho::refuseUsing(fn (Request $request, IpInfo $visitor, int $status) =>
    response()->view('not-available', [], $status));
```

The `ipwho` middleware must run before them; a rule without it throws an error and lets nobody through. A refusal is marked `Cache-Control: private, no-store`. If a CDN or page cache answers without running your app, your rules don't run, so don't let it cache the pages you guard.

## When there is no answer

**By default, a visitor whose country is unknown is let through**, by both `ipwho.block` and `ipwho.allow`. This includes the case where your daily lookups have run out. Use `unknown=block` (or `'unknown' => 'block'` in the config) to refuse unknown visitors instead. That also refuses visitors on your own machine or private network, and every new visitor while lookups can't be made.

A country that is already known stays known: if a later lookup for that address fails or is refused, the last answer is used.

A failed lookup never fails the request (an error thrown by your own `getIpUsing` or `skipWhen` callback is not caught). `$request->ipwho()->error` says what happened:

| `error` | Meaning |
| --- | --- |
| `no_public_ip` | The address is private, local or missing. Nothing was sent. |
| `not_found` | The API does not recognise the address. |
| `skipped` | Your `skipWhen` callback returned true. |
| `timeout`, `network_error`, `bad_response`, `http_500`, `runtime_unavailable` and similar | The lookup failed. It is tried again after a minute. When three lookups in a row time out or can't connect, no new lookup starts for 5 seconds, and each further one pauses them again until a lookup is answered; known answers are still used. |
| `invalid_api_key`, `missing_entitlement`, `rate_limit_exceeded`, `burst_limit_exceeded` and other [API refusals](https://www.ipwho.org/docs/gettingstarted/errors) (401, 403, 429) | The API refused. The package stops calling for a minute (a second for the burst limit), then tries again. |

Failures are written to your log as warnings (`'log' => false` turns that off). To report them your way, listen for `Ipwho\Laravel\Events\LookupFailed`. Your key is never in either.

Mistakes in your setup are different: a missing key, a wrong setting or a bad country code is an error on the first request that uses it.

## Behind a proxy

The package looks up `$request->ip()`, which follows Laravel's [trusted proxies](https://laravel.com/docs/requests#configuring-trusted-proxies). Behind a proxy or load balancer, name the ones you control, in `bootstrap/app.php`:

```php
$middleware->trustProxies(at: ['10.0.0.1']);
```

Leave one out, and every visitor looks like your proxy: you get no country, or, when the proxy has a public address (Cloudflare, for example), the proxy's country, with no error. Trust too much, and a visitor can choose their own address and get past your rules: `at: '*'` trusts whoever connects to your app, so use it only when your app can be reached through your proxy and no other way. With no proxy, leave it unset. On a host that puts the address in its own header, say where to find it (in a service provider's `boot()`):

```php
Ipwho::getIpUsing(fn (Request $request) => $request->header('CF-Connecting-IP')); // only if Cloudflare is in front
```

The guide to [a visitor's real IP address](https://www.ipwho.org/guides/get-visitor-ip-address) covers common hosts.

## Lookups and caching

Each new visitor address uses one lookup (IPv6 addresses in the same /64 share one). The answer is kept for 24 hours in your Laravel cache, and requests that arrive together share one lookup. An older answer is kept for up to 7 more days, and used only if a new lookup can't be made. Bots have IP addresses too, so count their traffic when you choose a plan.

**The cache driver matters.** PHP forgets everything between requests, so the store has to be shared: `database`, `redis`, `memcached` or `file`. With `array` or `null`, every request makes a lookup. The `database` store also needs its `cache_locks` table (Laravel's own migration creates it). Servers that don't share a cache each keep their own answers, and clearing the cache starts again. If the cache or its locks stop working, lookups are still made and you get a `cache_error` warning.

About `max_entries` addresses are kept, each with one small record used to drop the oldest.

## Options

Publish the config file with `php artisan vendor:publish --tag=ipwho-config`.

| `config/ipwho.php` | Default | |
| --- | --- | --- |
| `key` | `env('IPWHO_API_KEY')` | Sent in the `X-API-Key` header, never in the URL. |
| `timeout` | `1.5` | Time limit for a lookup, in seconds. libcurl can go past it while your server's DNS resolver is stuck. |
| `cache_ttl` | `86400` | How long an answer is kept, in seconds. |
| `max_entries` | `10000` | Most addresses kept in the cache. |
| `cache_store` | `null` (your default store) | A store from `config/cache.php`. |
| `unknown` | `'allow'` | What country rules do when the country is unknown: `'allow'` or `'block'`. |
| `status` | `403` | The status of a refusal. |
| `log` | `true` | Write failed lookups to your log. |

| Call, in a service provider's `boot()` | |
| --- | --- |
| `Ipwho::getIpUsing(fn (Request $request) => …)` | Where the visitor's address comes from. Default: `$request->ip()`. |
| `Ipwho::skipWhen(fn (Request $request) => …)` | Return true to make no lookup. Country rules then treat the country as unknown. |
| `Ipwho::refuseUsing(fn (Request $request, IpInfo $visitor, int $status) => …)` | Your own response to a refused visitor. Return null for the default. |

The calls go through Laravel's HTTP client, so your proxy settings apply and `Http::fake()` works in your tests. Tools that record your app's outgoing requests can see the `X-API-Key` header; the package asks Telescope to hide it.

## Privacy

The package sends visitors' IP addresses to IPWho.org, and keeps the answers in your cache. IP addresses can be personal data, so say so in your privacy notice.

## Links

- [IPWho.org](https://www.ipwho.org)
- [Free API key](https://www.ipwho.org/free-plan)
- [API documentation](https://www.ipwho.org/docs)
- [Block or redirect visitors by country in PHP](https://www.ipwho.org/guides/block-countries-php)
- [Source](https://github.com/lavrox/ipwho-integration-laravel)

Built and run by [Lavrox](https://lavrox.com). MIT licence.
