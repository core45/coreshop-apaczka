<?php

declare(strict_types=1);

return [
    // Credentials live in .env only; they are never logged or shown in the panel.
    'app_id' => env('APACZKA_APP_ID'),
    'app_secret' => env('APACZKA_APP_SECRET'),

    // true targets the Apaczka sandbox panel, false production.
    'sandbox' => (bool) env('APACZKA_SANDBOX', true),

    'base_urls' => [
        'production' => 'https://www.apaczka.pl/api/v2/',
        'sandbox' => 'https://panel-sandbox.apaczka.pl/api/v2/',
    ],

    // HTTP timeouts in seconds. 'quote' applies to live prices at checkout, 'points' to the
    // whole-country pickup point lists.
    'timeouts' => [
        'quote' => 3,
        'default' => 15,
        'points' => 120,
    ],

    // Seconds a signed request stays valid.
    'expires_seconds' => 300,

    // Cash on delivery ceiling in grosze.
    'cod' => [
        'max_amount' => (int) env('APACZKA_COD_MAX_AMOUNT', 500000),
    ],

    'quote' => [
        'breaker_seconds' => 120,
        'request_budget_ms' => 4000,
        // A cart quoted as more parcels than this gets the zone rate, without an Apaczka call.
        'max_parcels' => 20,
    ],

    // Cron expressions for the scheduled syncs.
    'schedule' => [
        'services' => '20 3 * * *',
        'points' => '40 3 * * *',
        'refresh' => '25 */2 * * *',
    ],

    'map' => [
        'script_url' => 'https://mapa.apaczka.pl/client/apaczka.map.js',
        'supplier_aliases' => [],
    ],

    'tracking_url' => null,

    // apaczka:refresh-shipments skips unfinished shipments with no news (creation or an event)
    // for this many days, so a parcel stuck in an exception state is not polled forever.
    'refresh' => [
        'max_age_days' => 45,
    ],

    // The owner confirms the privacy policy names Apaczka as a recipient of customer data.
    'privacy_confirmed' => (bool) env('APACZKA_PRIVACY_CONFIRMED', false),

    'filament' => [
        'panel_id' => 'admin',
        'navigation_group' => null,
    ],
];
