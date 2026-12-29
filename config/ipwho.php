<?php

// IPWho.org IP geolocation. https://www.ipwho.org/docs
return [

    // Sent in the X-API-Key header, never in the URL. Free key: https://www.ipwho.org/free-plan
    'key' => env('IPWHO_API_KEY'),

    // Time limit for a lookup, in seconds. A stuck DNS resolver can go past it.
    'timeout' => 1.5,

    // How long an answer is kept, in seconds.
    'cache_ttl' => 86400,

    // Most addresses kept in the cache.
    'max_entries' => 10000,

    // A store from config/cache.php, or null for your default store. It must be
    // shared between requests: "array" and "null" do not work here.
    'cache_store' => null,

    // What country rules do with a visitor whose country is unknown: "allow" or "block".
    'unknown' => 'allow',

    // The status of a refusal, 400 to 599.
    'status' => 403,

    // Print failed lookups to your log as warnings.
    'log' => true,

];
