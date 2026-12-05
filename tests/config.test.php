<?php
// Config for local Playwright runs: SQLite in /tmp, mock Stripe, no outbound calls (dry run).
// Contains no secrets – safe to commit.
return [
    'site_url' => 'http://127.0.0.1:8080',
    'db' => ['dsn' => 'sqlite:' . sys_get_temp_dir() . '/pawvio-e2e.sqlite', 'user' => null, 'pass' => null],
    'meta' => ['pixel_id' => '1034074726404564', 'access_token' => '', 'test_event_code' => 'TEST17013', 'graph_version' => 'v26.0'],
    'stripe' => ['secret_key' => '', 'webhook_secret' => 'whsec_e2e', 'mock' => true],
    'klaviyo' => ['private_key' => '', 'revision' => '2026-10-15'],
    'admin' => ['password_hash' => '$2y$10$t752O8W4gUD2eXiUAHGoSuJWPUO0EtESNEd.oRt2xceVSxJativ5u' /* password: e2e-admin */],
    'cron_key' => 'e2e',
];
