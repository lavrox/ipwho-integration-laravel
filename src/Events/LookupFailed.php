<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Events;

/**
 * A lookup failed or was refused. Listen for it to report failures your way.
 * Nothing in it holds your API key, and an error in a listener is ignored.
 */
final class LookupFailed
{
    /**
     * @param  string  $code  For example "timeout" or "invalid_api_key". "cache_error" means the cache is not working.
     * @param  int|null  $status  The HTTP status, when the API answered.
     */
    public function __construct(
        public readonly string $code,
        public readonly ?int $status,
        public readonly string $message,
    ) {}
}
