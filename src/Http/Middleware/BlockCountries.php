<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Http\Middleware;

/** The "ipwho.block" middleware: refuses visitors from the listed countries. */
class BlockCountries extends CountryGate
{
    protected const NAME = 'ipwho.block';

    protected function refuses(array $codes, string $code): bool
    {
        return in_array($code, $codes, true);
    }
}
