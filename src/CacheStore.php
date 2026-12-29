<?php

declare(strict_types=1);

namespace Ipwho\Laravel;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use RuntimeException;
use Throwable;

/** Laravel's cache, made safe to use while serving a request: nothing here throws. */
class CacheStore
{
    private bool $failed = false;

    public function __construct(private readonly Repository $cache, private readonly Closure $onFailure) {}

    public function get(string $key): mixed
    {
        return $this->guard(fn () => $this->cache->get($key), null);
    }

    /** A null number of seconds keeps the value for good. */
    public function put(string $key, mixed $value, ?int $seconds): void
    {
        $this->guard(function () use ($key, $value, $seconds): void {
            // Some stores (Memcached) answer false when they are down. The
            // database store also does when nothing changed, so look first.
            if (! $this->cache->put($key, $value, $seconds) && $this->cache->get($key) !== $value) {
                throw new RuntimeException('not saved');
            }
        }, null);
    }

    public function add(string $key, mixed $value, int $seconds): bool
    {
        return (bool) $this->guard(fn () => $this->cache->add($key, $value, $seconds), false);
    }

    public function forget(string $key): void
    {
        $this->guard(fn () => $this->cache->forget($key), null);
    }

    /** The next number of a counter that is kept for good. */
    public function increment(string $key): int
    {
        return (int) $this->guard(function () use ($key) {
            $this->cache->add($key, 0);

            return $this->cache->increment($key);
        }, 0);
    }

    /**
     * Takes a lock without waiting.
     *
     * @return Closure|null The way to release it, or null if someone else has it.
     *                      A store with no locks always says yes.
     */
    public function lock(string $name, int $seconds): ?Closure
    {
        $none = static function (): void {};

        return $this->guard(function () use ($name, $seconds, $none) {
            $store = $this->cache->getStore();

            if (! $store instanceof LockProvider) {
                return $none;
            }

            $lock = $store->lock($name, $seconds);

            if (! $lock->get()) {
                return null;
            }

            return function () use ($lock): void {
                $this->guard(fn () => $lock->release(), null);
            };
        }, $none);
    }

    /**
     * Whether the store keeps a value and gives out a lock, both under a name
     * nobody else uses. A store that is down may only say no, without an error.
     */
    public function works(string $key): bool
    {
        $this->put($key, 'ok', 5);
        $release = $this->get($key) === 'ok' ? $this->lock($key.':lock', 5) : null;
        $this->forget($key);

        if ($release === null) {
            $this->fail();

            return false;
        }

        $release();

        return true;
    }

    private function fail(): void
    {
        if ($this->failed) {
            return;
        }

        $this->failed = true;
        ($this->onFailure)();
    }

    private function guard(Closure $work, mixed $fallback): mixed
    {
        try {
            return $work();
        } catch (Throwable) {
            // The exception is not passed on: it can hold connection details.
            $this->fail();

            return $fallback;
        }
    }
}
