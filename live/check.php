<?php

// One real lookup through the package, run from the root of a new Laravel app.

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Ipwho\Laravel\Ipwho;

require getcwd().'/vendor/autoload.php';

if (trim((string) getenv('IPWHO_API_KEY')) === '') {
    echo "LIVE FAIL IPWHO_API_KEY is empty\n";
    exit(1);
}

try {
    $app = require getcwd().'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    // A fresh file cache, so nothing is answered from before, and more time than a web request gets.
    config(['cache.default' => 'file', 'ipwho.timeout' => 10, 'ipwho.log' => false]);

    $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '91.0.0.1']);
    $info = $app->make(Ipwho::class)->resolve($request);

    if ($info->error !== null
        || preg_match('/^[A-Z]{2}$/D', (string) $info->countryCode) !== 1
        || $info->currency === null
        || $info->timezone === null) {
        echo 'LIVE FAIL error='.($info->error ?? 'incomplete_answer')."\n";
        exit(1);
    }

    echo "LIVE OK country={$info->countryCode} currency={$info->currency} timezone={$info->timezone}\n";
} catch (Throwable $error) {
    echo 'LIVE FAIL '.get_class($error)."\n";
    exit(1);
}
