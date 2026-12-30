<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Tests;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Ipwho\Laravel\CacheStore;
use Ipwho\Laravel\Events\LookupFailed;
use Ipwho\Laravel\Ipwho;
use Ipwho\Laravel\LookupClient;

/** How requests in different processes share the cache, a lock and the pauses. */
class SharingTest extends TestCase
{
    private const GOOD = 200;

    /** @var list<Lock> Locks a test holds as if it were another request. */
    private array $held = [];

    protected function tearDown(): void
    {
        foreach ($this->held as $lock) {
            $lock->release();
        }

        parent::tearDown();
    }

    private function holdLock(string $ip): Lock
    {
        $lock = Cache::lock(LookupClient::entryKey($ip).':lock', 30);
        $this->assertTrue((bool) $lock->get());

        return $this->held[] = $lock;
    }

    private function client(Closure $transport, float $timeout = 1.5, ?Closure $sleep = null): LookupClient
    {
        return new LookupClient(
            'test-key',
            $transport,
            new CacheStore(Cache::store(), static function (): void {}),
            $timeout,
            86400,
            10000,
            static function (): void {},
            static fn (): float => (float) now()->format('U.u'),
            $sleep ?? static function (int $microseconds): void {
                usleep($microseconds);
            },
        );
    }

    private function answering(int &$calls): Closure
    {
        return function () use (&$calls): array {
            $calls++;

            return [self::GOOD, json_encode($this->germany())];
        };
    }

    public function test_a_request_waits_for_the_one_already_looking_the_address_up(): void
    {
        $theirs = 0;
        $mine = 0;
        $lock = $this->holdLock('91.0.0.1');
        $other = $this->client($this->answering($theirs));

        $client = $this->client($this->answering($mine), sleep: function () use ($lock, $other): void {
            $lock->release();
            $other->find('91.0.0.1');
        });

        $this->assertSame('DE', $client->find('91.0.0.1')->countryCode);
        $this->assertSame([1, 0], [$theirs, $mine]);
    }

    public function test_waiting_stops_at_the_time_limit(): void
    {
        $calls = 0;
        $this->holdLock('91.0.0.1');
        $started = microtime(true);

        $visitor = $this->client($this->answering($calls), timeout: 0.2)->find('91.0.0.1');

        $this->assertSame('timeout', $visitor->error);
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertSame(0, $calls);
    }

    public function test_a_known_answer_is_served_without_waiting_while_another_request_refreshes_it(): void
    {
        $calls = 0;
        $client = $this->client($this->answering($calls));
        $client->find('91.0.0.1');
        $this->travel(25)->hours();
        $this->holdLock('91.0.0.1');

        $this->assertSame('DE', $client->find('91.0.0.1')->countryCode);
        $this->assertSame(1, $calls);
    }

    public function test_a_late_burst_refusal_does_not_cut_a_longer_pause(): void
    {
        $calls = 0;
        $client = null;
        $client = $this->client(function (string $url) use (&$client, &$calls): array {
            $calls++;

            if (str_contains($url, '91.0.0.1?')) {
                // While this one is in flight, another is told the day's lookups are used up.
                $client->find('91.0.0.2');

                return [429, '{"error":"burst_limit_exceeded"}'];
            }

            return [429, '{"error":"rate_limit_exceeded"}'];
        });

        $client->find('91.0.0.1');
        $this->travel(2)->seconds();

        $this->assertSame('rate_limit_exceeded', $client->find('91.0.0.3')->error);
        $this->assertSame(2, $calls);
    }

    public function test_it_works_on_the_database_cache_store(): void
    {
        Schema::create('cache', function ($table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Schema::create('cache_locks', function ($table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
        config(['ipwho.cache_store' => 'database', 'ipwho.max_entries' => 2]);
        $this->app->forgetInstance(Ipwho::class);

        foreach (['91.0.0.1', '91.0.0.1', '91.0.0.2', '91.0.0.3'] as $ip) {
            $this->visit($ip)->assertJsonPath('countryCode', 'DE');
        }

        $this->assertCount(3, $this->calls);
        // Two answers, their two slots and the counter: the first address was dropped.
        $this->assertSame(5, DB::table('cache')->count());

        $this->visit('91.0.0.1');
        $this->assertCount(4, $this->calls);
    }

    public function test_a_memcached_server_that_is_down_does_not_stop_lookups(): void
    {
        if (! extension_loaded('memcached')) {
            $this->markTestSkipped('needs the memcached extension');
        }

        // Nothing listens on port 1. The store and its lock then just answer false.
        config([
            'cache.stores.down' => ['driver' => 'memcached', 'servers' => [['host' => '127.0.0.1', 'port' => 1, 'weight' => 100]]],
            'ipwho.cache_store' => 'down',
        ]);
        $seen = [];
        Event::listen(function (LookupFailed $event) use (&$seen) {
            $seen[] = $event->code;
        });
        $started = microtime(true);

        $this->visit('91.0.0.1')->assertJsonPath('countryCode', 'DE')->assertJsonPath('error', null);

        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertCount(1, $this->calls);
        $this->assertSame(['cache_error'], $seen);
    }

    public function test_a_broken_cache_does_not_fail_the_request(): void
    {
        // The database store without its tables.
        config(['ipwho.cache_store' => 'database']);

        $this->visit('91.0.0.1')->assertOk()->assertJsonPath('countryCode', 'DE');
    }
}
