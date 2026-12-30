<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Ipwho\Laravel\Countries;
use Ipwho\Laravel\IpInfo;
use Ipwho\Laravel\Ipwho;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A country rule. Its parameters are country codes, then optionally
 * "unknown=block" and "status=451".
 */
abstract class CountryGate
{
    protected const NAME = '';

    public function __construct(private readonly Ipwho $ipwho) {}

    public function handle(Request $request, Closure $next, string ...$parameters): Response
    {
        [$codes, $unknown, $status] = $this->settings($parameters);

        $visitor = $request->attributes->get('ipwho');

        // Never let a request through because the lookup was forgotten.
        if (! $visitor instanceof IpInfo) {
            throw new LogicException(static::NAME.': add the "ipwho" middleware before it');
        }

        $blocked = $visitor->countryCode === null
            ? $unknown === 'block'
            : $this->refuses($codes, strtoupper($visitor->countryCode));

        return $blocked ? $this->ipwho->refusal($request, $visitor, $status) : $next($request);
    }

    /**
     * The rule as a middleware string, checked now rather than on the first visit.
     *
     * @param  array<string>|string  $countries
     */
    public static function using(array|string $countries, ?string $unknown = null, ?int $status = null): string
    {
        $parameters = static::check(Countries::codes((array) $countries, static::NAME));

        if ($unknown !== null) {
            $parameters[] = 'unknown='.Countries::unknown($unknown, static::NAME);
        }

        if ($status !== null) {
            $parameters[] = 'status='.Countries::status($status, static::NAME);
        }

        return static::class.':'.implode(',', $parameters);
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    protected static function check(array $codes): array
    {
        return $codes;
    }

    /** @param list<string> $codes */
    abstract protected function refuses(array $codes, string $code): bool;

    /**
     * @param  array<string>  $parameters
     * @return array{0: list<string>, 1: string, 2: int}
     */
    private function settings(array $parameters): array
    {
        $codes = [];
        $unknown = config('ipwho.unknown', 'allow');
        $status = config('ipwho.status', 403);

        foreach ($parameters as $parameter) {
            [$name, $value] = array_pad(explode('=', trim($parameter), 2), 2, null);

            if ($value === null) {
                $codes[] = $name;
            } elseif ($name === 'unknown') {
                $unknown = $value;
            } elseif ($name === 'status') {
                $status = ctype_digit($value) ? (int) $value : $value;
            } else {
                throw new InvalidArgumentException(static::NAME.": \"{$name}\" is not a setting");
            }
        }

        return [
            static::check(Countries::codes($codes, static::NAME)),
            Countries::unknown($unknown, static::NAME),
            Countries::status($status, static::NAME),
        ];
    }
}
