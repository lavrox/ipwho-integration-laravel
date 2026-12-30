<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Http\Middleware;

use InvalidArgumentException;

/** The "ipwho.allow" middleware: lets through only visitors from the listed countries (see "unknown"). */
class AllowCountries extends CountryGate
{
    protected const NAME = 'ipwho.allow';

    protected static function check(array $codes): array
    {
        if ($codes === []) {
            throw new InvalidArgumentException('ipwho.allow: the list is empty, which would block every country');
        }

        return $codes;
    }

    protected function refuses(array $codes, string $code): bool
    {
        return ! in_array($code, $codes, true);
    }
}
