<?php

return [
    // The ShopAdapter of this application (Voikit\Contracts\ShopAdapter)
    'adapter' => env('VOIKIT_ADAPTER'),

    // The Voikit server this shop pairs with (the owner may type another on the connect page)
    'base_url' => env('VOIKIT_URL', 'https://voikit.com'),

    // The worker's three tables (after the connection's own prefix)
    'table_prefix' => 'voikit_',
    'connection' => null,

    // Where Voikit's live questions arrive (POST {path}/ops/<key>, {path}/ping); null: the app adds its own route
    'ops_path' => 'voikit',

    // What this request queued is sent right after the response (a few seconds at most); the rest by voikit:work
    'deliver_now' => true,

    // What the Voikit panel shows as the connector
    'connector' => ['name' => 'voikit-connector-php', 'version' => \Voikit\Connector::SDK_VERSION],
];
