<?php

declare(strict_types=1);

namespace Ipwho\Laravel;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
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
        $this->guard(fn () => $this->cache->put($key, $value, $seconds), null);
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

    private function guard(Closure $work, mixed $fallback): mixed
    {
        try {
            return $work();
        } catch (Throwable) {
            // The exception is not passed on: it can hold connection details.
            if (! $this->failed) {
                $this->failed = true;
                ($this->onFailure)();
            }

            return $fallback;
        }
    }
}
