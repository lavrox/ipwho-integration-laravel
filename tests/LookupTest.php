<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Ipwho\Laravel\Events\LookupFailed;
use Ipwho\Laravel\Facades\Ipwho as IpwhoFacade;
use Ipwho\Laravel\Ipwho;
use RuntimeException;

class LookupTest extends TestCase
{
    public function test_it_sets_country_currency_time_zone_and_vpn_and_tor_flags(): void
    {
        $body = $this->visit('91.0.0.1')->assertOk()->json();

        $this->assertSame('91.0.0.1', $body['ip']);
        $this->assertSame('DE', $body['countryCode']);
        $this->assertSame('Germany', $body['country']);
        $this->assertTrue($body['isEU']);
        $this->assertSame('EUR', $body['currency']);
        $this->assertSame('Europe/Berlin', $body['timezone']);
        $this->assertFalse($body['isVpn']);
        $this->assertFalse($body['isTor']);
        $this->assertNull($body['error']);
        $this->assertSame('40211', $body['data']['geoLocation']['postal_Code']); // the API's own key names
        $this->assertArrayNotHasKey('current_time', $body['data']['timezone']);
    }

    public function test_an_address_with_no_known_country_gives_nulls_not_in_the_eu(): void
    {
        // The shape returned for 2606:4700:4700::1111 on 29 December 2026.
        $this->reply = fn () => Http::response(['success' => true, 'data' => [
            'currency' => null,
            'geoLocation' => ['countryCode' => null, 'country' => null, 'is_in_eu' => true],
        ]]);

        $body = $this->visit('2606:4700:4700::1111')->assertOk()->json();

        foreach (['countryCode', 'isEU', 'currency', 'timezone', 'isVpn', 'error'] as $field) {
            $this->assertNull($body[$field], $field);
        }
    }

    public function test_it_asks_for_the_documented_url_with_the_key_in_a_header(): void
    {
        $this->visit('91.0.0.1');

        $this->assertSame('https://api.ipwho.org/ip/91.0.0.1?get=geoLocation,timezone,currency,security', $this->calls[0]->url());
        $this->assertSame(['test-key'], $this->calls[0]->header('X-API-Key'));
        $this->assertSame(['ipwho-laravel/0.1.0'], $this->calls[0]->header('User-Agent'));
    }

    public function test_repeat_requests_from_one_address_make_one_lookup_even_in_a_new_process(): void
    {
        $this->visit('91.0.0.1')->assertJsonPath('countryCode', 'DE');
        $this->visit('91.0.0.1')->assertJsonPath('countryCode', 'DE');

        // Under PHP-FPM nothing but the cache survives a request.
        $this->app->forgetInstance(Ipwho::class);
        $this->visit('91.0.0.1')->assertJsonPath('countryCode', 'DE');

        $this->assertCount(1, $this->calls);
    }

    public function test_it_looks_an_address_up_again_when_the_cache_time_is_over(): void
    {
        $this->visit('91.0.0.1');
        $this->travel(23)->hours();
        $this->visit('91.0.0.1');
        $this->assertCount(1, $this->calls);

        $this->travel(2)->hours();
        $this->visit('91.0.0.1');
        $this->assertCount(2, $this->calls);
    }

    public function test_it_keeps_at_most_max_entries_addresses(): void
    {
        config(['ipwho.max_entries' => 1]);

        $this->visit('91.0.0.1');
        $this->visit('91.0.0.2');
        $this->visit('91.0.0.1');

        $this->assertCount(3, $this->calls);
    }

    public function test_an_address_that_was_refreshed_still_counts_towards_max_entries(): void
    {
        config(['ipwho.max_entries' => 1]);

        $this->visit('91.0.0.1');
        $this->travel(6)->days();
        $this->visit('91.0.0.1');
        $this->travel(6)->days();
        $this->visit('91.0.0.2');
        $this->visit('91.0.0.1');

        $this->assertCount(4, $this->calls);
    }

    public function test_private_reserved_and_broken_addresses_are_not_sent(): void
    {
        $addresses = [null, '10.0.0.1', '192.168.1.5', '::1', 'fd00::1', '::ffff:127.0.0.1', 'garbage',
            '192.0.2.1', '198.51.100.7', '203.0.113.9', '2001:db8::1', '64:ff9b::5b00:1'];

        foreach ($addresses as $ip) {
            $this->visit($ip)->assertOk()->assertJsonPath('error', 'no_public_ip');
        }

        $this->assertSame([], $this->calls);
    }

    public function test_it_cleans_ports_and_ipv4_written_as_ipv6(): void
    {
        $this->visit('91.0.0.1:5555')->assertJsonPath('ip', '91.0.0.1');
        $this->visit('::ffff:91.0.0.2')->assertJsonPath('ip', '91.0.0.2');
        $this->visit('[2a02:8100::1]:443')->assertJsonPath('ip', '2a02:8100::1');
    }

    public function test_ipv6_addresses_in_one_64_share_a_lookup_each_keeping_its_own_ip(): void
    {
        $this->visit('2a02:8100:1:2::1')->assertJsonPath('ip', '2a02:8100:1:2::1');
        $this->visit('2a02:8100:0001:0002:ffff:ffff:ffff:ffff')
            ->assertJsonPath('ip', '2a02:8100:0001:0002:ffff:ffff:ffff:ffff')
            ->assertJsonPath('countryCode', 'DE');
        $this->assertCount(1, $this->calls);

        $this->visit('2a02:8100:1:3::1');
        $this->visit('2a02:8100::1');
        $this->assertCount(3, $this->calls);
    }

    public function test_a_visitor_cannot_pick_their_address_past_the_trusted_proxy(): void
    {
        $this->visit('8.8.4.4, 91.0.0.1')->assertJsonPath('ip', '91.0.0.1');
    }

    public function test_a_forwarded_header_is_not_trusted_unless_laravel_is_told_to(): void
    {
        TrustProxies::flushState();

        $this->visit('91.0.0.1')->assertJsonPath('error', 'no_public_ip');
        $this->assertSame([], $this->calls);
    }

    public function test_a_custom_source_and_skip_hook(): void
    {
        IpwhoFacade::getIpUsing(fn (Request $request) => '91.0.0.9');
        IpwhoFacade::skipWhen(fn (Request $request) => $request->is('health'));

        $this->visit(null)->assertJsonPath('ip', '91.0.0.9');
        $this->visit(null, '/health')->assertJsonPath('error', 'skipped');
        $this->assertCount(1, $this->calls);
    }

    public function test_failures_never_fail_the_request_and_say_why(): void
    {
        $cases = [
            'not_found' => fn () => Http::response(['success' => false, 'message' => 'Reserved range/Invalid IP address'], 404),
            'invalid_api_key' => fn () => Http::response(['error' => 'invalid_api_key'], 401),
            'missing_entitlement' => fn () => Http::response(['error' => 'missing_entitlement'], 403),
            'rate_limit_exceeded' => fn () => Http::response(['error' => 'rate_limit_exceeded'], 429),
            'runtime_unavailable' => fn () => Http::response(['error' => 'runtime_unavailable'], 503),
            'http_500' => fn () => Http::response(['success' => false, 'message' => 'lookup error'], 500),
            'http_302' => fn () => Http::response('', 302, ['Location' => 'https://example.com']),
            'http_404' => fn () => Http::response('<html>not found</html>', 404),
            'bad_response' => fn () => Http::response('<html>', 200),
            'network_error' => fn () => throw new ConnectionException('cURL error 7: refused'),
            'timeout' => fn () => throw new ConnectionException('cURL error 28: timed out'),
        ];
        $seen = [];
        Event::listen(function (LookupFailed $event) use (&$seen) {
            $seen[] = $event->code;
        });
        $number = 1;

        foreach ($cases as $code => $reply) {
            $this->reply = $reply;
            $this->travel(2)->minutes(); // past any pause
            $this->visit('91.0.0.'.$number++)->assertOk()
                ->assertJsonPath('error', $code)
                ->assertJsonPath('countryCode', null)
                ->assertJsonPath('data', null);
        }

        $this->assertSame(array_values(array_diff(array_keys($cases), ['not_found'])), $seen);
    }

    public function test_a_failure_is_tried_again_after_a_minute(): void
    {
        $this->reply = fn ($request, $number) => $number === 1 ? Http::response('', 500) : Http::response($this->germany());

        $this->visit('91.0.0.1')->assertJsonPath('error', 'http_500');
        $this->visit('91.0.0.1')->assertJsonPath('error', 'http_500');
        $this->assertCount(1, $this->calls);

        $this->travel(61)->seconds();
        $this->visit('91.0.0.1')->assertJsonPath('countryCode', 'DE');
    }

    public function test_three_timeouts_or_network_errors_in_a_row_pause_lookups_for_a_few_seconds(): void
    {
        foreach ([1 => ['cURL error 28: timed out', 'timeout'], 2 => ['cURL error 7: refused', 'network_error']] as $block => [$message, $code]) {
            $down = fn () => throw new ConnectionException($message);
            $fails = fn (int $host) => $this->visit("91.0.{$block}.{$host}")->assertJsonPath('error', $code);
            $works = fn (int $host) => $this->visit("91.0.{$block}.{$host}")->assertJsonPath('countryCode', 'DE')->assertJsonPath('error', null);

            $this->travel(2)->minutes();
            $this->reply = null;
            $works(9);
            $this->travel(25)->hours();
            $this->calls = [];

            // Two failures, then an answer: the count starts again.
            $this->reply = $down;
            $fails(1);
            $fails(2);
            $this->reply = null;
            $works(3);

            $this->reply = $down;
            $fails(4);
            $fails(5);
            $fails(6);
            $this->assertCount(6, $this->calls);
            $fails(7); // paused: not sent
            $works(9); // a known answer is still used
            $this->assertCount(6, $this->calls);

            // After the pause, one more failure pauses again.
            $this->travel(6)->seconds();
            $fails(7);
            $fails(8);
            $this->assertCount(7, $this->calls);

            $this->travel(6)->seconds();
            $this->reply = null;
            $works(8);
            $this->reply = $down;
            $fails(10);
            $this->reply = null;
            $works(11);
            $this->assertCount(10, $this->calls);
        }
    }

    public function test_after_a_refusal_it_stops_calling_for_a_minute(): void
    {
        foreach ([1 => 401, 2 => 403, 3 => 429] as $block => $status) {
            $this->travel(2)->minutes();
            $this->calls = [];
            $this->reply = fn () => Http::response(['error' => 'rate_limit_exceeded'], $status);

            $this->visit("91.0.{$block}.1");
            $this->visit("91.0.{$block}.2")->assertJsonPath('error', 'rate_limit_exceeded');
            $this->assertCount(1, $this->calls, (string) $status);

            $this->travel(61)->seconds();
            $this->visit("91.0.{$block}.2");
            $this->assertCount(2, $this->calls, (string) $status);
        }
    }

    public function test_after_a_burst_limit_it_calls_again_about_a_second_later(): void
    {
        $this->reply = fn ($request, $number) => $number === 1
            ? Http::response(['error' => 'burst_limit_exceeded'], 429)
            : Http::response($this->germany());

        $this->visit('91.0.0.1');
        $this->travel(2)->seconds();
        $this->visit('91.0.0.1')->assertJsonPath('countryCode', 'DE');
    }

    public function test_a_known_country_is_kept_when_a_later_lookup_fails_or_is_refused(): void
    {
        foreach ([500 => '91.0.1.1', 429 => '91.0.2.1'] as $status => $ip) {
            $this->reply = null;
            $this->travel(2)->minutes();
            $this->visit($ip)->assertJsonPath('countryCode', 'DE');

            $this->reply = fn () => Http::response(['error' => 'rate_limit_exceeded'], $status);
            $this->travel(25)->hours();

            foreach ([1, 2, 3] as $try) {
                $this->visit($ip)->assertJsonPath('countryCode', 'DE')->assertJsonPath('error', null);
                $this->travel(61)->seconds();
            }
        }
    }

    public function test_nothing_logged_or_dispatched_contains_the_key(): void
    {
        config(['ipwho.key' => 'secret-key-123']);
        $this->reply = fn ($request, $number) => $number === 1
            ? throw new RuntimeException('bad header: secret-key-123')
            : Http::response(['error' => 'secret-key-123'], 500);
        $log = Log::spy();
        $seen = [];
        Event::listen(function (LookupFailed $event) use (&$seen) {
            $seen[] = $event->code.' '.$event->message;
        });

        $this->visit('91.0.0.1')->assertJsonPath('error', 'network_error');
        $this->visit('91.0.0.2')->assertJsonPath('error', 'http_500');

        $this->assertCount(2, $seen);
        $this->assertStringNotContainsString('secret-key-123', implode(' ', $seen));
        $log->shouldHaveReceived('warning')
            ->withArgs(fn (string $message) => ! str_contains($message, 'secret-key-123'))
            ->twice();
    }

    public function test_a_broken_listener_or_log_does_not_fail_the_request(): void
    {
        $this->reply = fn () => Http::response([], 500);
        Log::shouldReceive('warning')->andThrow(new RuntimeException('log down'));
        Event::listen(function (LookupFailed $event) {
            throw new RuntimeException('listener down');
        });

        $this->visit('91.0.0.1')->assertOk()->assertJsonPath('error', 'http_500');
    }

    public function test_it_warns_once_when_a_forwarded_request_has_no_public_address(): void
    {
        $seen = [];
        Event::listen(function (LookupFailed $event) use (&$seen) {
            $seen[] = $event->message;
        });

        $this->visit(null);
        $this->assertSame([], $seen); // local development: nothing forwarded, nothing to say

        $this->visit('10.0.0.1');
        $this->app->forgetInstance(Ipwho::class);
        $this->visit('10.0.0.2');

        $this->assertCount(1, $seen);
        $this->assertStringContainsString('trusted proxies', $seen[0]);
    }

    public function test_setup_mistakes_fail_loudly_on_first_use(): void
    {
        $good = config('ipwho');
        $mistakes = [
            ['key' => null], ['key' => '  '], ['key' => "two\nlines"], ['timeout' => '1.5'], ['timeout' => 0],
            ['cache_ttl' => '50'], ['cache_ttl' => -1], ['max_entries' => 0], ['max_entries' => null],
            ['unknown' => 'deny'], ['status' => '403'], ['status' => 200], ['cache_store' => 'no-such-store'],
        ];

        foreach ($mistakes as $mistake) {
            config(['ipwho' => $mistake + $good]);
            $this->app->forgetInstance(Ipwho::class);

            $response = $this->visit('91.0.0.1')->assertStatus(500);

            $this->assertInstanceOf(InvalidArgumentException::class, $response->exception, json_encode($mistake));
        }

        $this->assertSame([], $this->calls);
    }
}
