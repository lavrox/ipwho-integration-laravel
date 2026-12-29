<?php

// A runnable example. In a new Laravel app with ipwho/laravel installed:
//
//   1. Put IPWHO_API_KEY=your-key in .env
//   2. Replace routes/web.php with this file
//   3. php artisan serve
//
// From your own machine the address is private, so no lookup is made and the
// answer is {"error":"no_public_ip"}. To try a visitor's address, trust your own
// machine as a proxy in bootstrap/app.php (while testing only):
//
//   $middleware->trustProxies(at: '127.0.0.1');
//
//   curl -H 'X-Forwarded-For: 91.0.0.1' http://127.0.0.1:8000/

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Ipwho\Laravel\Http\Middleware\AllowCountries;

Route::middleware('ipwho')->group(function () {
    Route::get('/', function (Request $request) {
        $visitor = $request->ipwho();

        return response()->json([
            'countryCode' => $visitor->countryCode,
            'currency' => $visitor->currency,
            'timezone' => $visitor->timezone,
            'isVpn' => $visitor->isVpn,
            'isTor' => $visitor->isTor,
            'error' => $visitor->error,
        ]);
    });

    // Refused for the listed countries.
    Route::get('/shop', fn (Request $request) => 'Shop open. Prices in '.($request->ipwho()->currency ?? 'USD').".\n")
        ->middleware('ipwho.block:AQ');

    // Only for Australia and New Zealand, and refused when the country is unknown.
    Route::get('/anz', fn () => "Kia ora, and g'day.\n")
        ->middleware(AllowCountries::using(['AU', 'NZ'], unknown: 'block'));
});
