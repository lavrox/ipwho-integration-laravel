<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void getIpUsing(\Closure $callback)
 * @method static void skipWhen(\Closure $callback)
 * @method static void refuseUsing(\Closure $callback)
 * @method static \Ipwho\Laravel\IpInfo resolve(\Illuminate\Http\Request $request)
 *
 * @see \Ipwho\Laravel\Ipwho
 */
final class Ipwho extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Ipwho\Laravel\Ipwho::class;
    }
}
