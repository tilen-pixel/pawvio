<?php
// Copy to config.php (git-ignored) and fill in. On the server put it ONE LEVEL ABOVE the web root
// (e.g. ~/pawvio-config.php) and point PAWVIO_CONFIG to it, or keep it next to index.html –
// .htaccess blocks direct access either way.
return [
    'site_url' => 'https://pawvio.pixel-aura.si',

    // MySQL on the server, SQLite locally / in tests.
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=pawvio;charset=utf8mb4',
        // 'dsn' => 'sqlite:' . __DIR__ . '/pawvio.sqlite',
        'user' => 'pawvio',
        'pass' => '',
    ],

    'meta' => [
        'pixel_id'        => '1034074726404564',
        'access_token'    => '',          // CAPI token (secret). Empty = dry run: payloads stored, nothing sent.
        'test_event_code' => 'TEST17013', // remove in production
        'graph_version'   => 'v26.0',
    ],

    'stripe' => [
        'secret_key'     => '',            // sk_test_... (secret)
        'webhook_secret' => '',            // whsec_... (secret)
        'mock'           => false,         // true = local fake checkout, no Stripe account needed
    ],

    'klaviyo' => [
        'private_key' => '',               // pk_... (secret). Empty = dry run.
        'revision'    => '2026-10-15',
    ],

    'admin' => [
        // Either a hash: password_hash('your-password', PASSWORD_DEFAULT)
        'password_hash' => '',
        // …or a plain password (min. 10 chars) if you cannot run PHP to hash it. This file is not web-readable.
        'password' => '',
    ],

    // Shared secret for hitting api/cron.php over HTTP (?key=...) if the host has no CLI cron.
    'cron_key' => '',
];
