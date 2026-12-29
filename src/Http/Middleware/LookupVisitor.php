<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Ipwho\Laravel\IpInfo;
use Ipwho\Laravel\Ipwho;
use Symfony\Component\HttpFoundation\Response;

/** The "ipwho" middleware: looks up the visitor, so $request->ipwho() works. */
class LookupVisitor
{
    public function __construct(private readonly Ipwho $ipwho) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->attributes->get('ipwho') instanceof IpInfo) {
            $request->attributes->set('ipwho', $this->ipwho->resolve($request));
        }

        return $next($request);
    }
}
