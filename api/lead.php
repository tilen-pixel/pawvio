<?php
declare(strict_types=1);
// POST /api/lead – Gelenk-Check form.
// 1. logs the lead, 2. queues CAPI Lead with the SAME event_id the browser Pixel uses,
// 3. queues Klaviyo profile (breed, country, campaign) + "Gelenk-Check requested" event.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/jobs.php';
require_method('POST');

$in = json_in();
$ctx = tracking_context($in);
$email = filter_var(trim((string) ($in['email'] ?? '')), FILTER_VALIDATE_EMAIL);
$eventId = clean($in['event_id'] ?? null, 64, '/^[a-f0-9\-]{16,64}$/i');
$market = $ctx['market'] ? market_config($ctx['market']) : null;
if (!$email || !$eventId || !$market || ($in['marketing_consent'] ?? false) !== true) json_out(['error' => 'invalid'], 422);

log_event('lead', $ctx, ['event_id' => $eventId, 'email_hash' => hash_pii($email)]);

$jobs = [];
if ($ctx['consent']) {
    $event = capi_event('Lead', $eventId, time(), $ctx, [
        'content_name' => $ctx['breed'], 'content_category' => 'gelenk-check', 'currency' => $market['price']['currency'], 'value' => 0,
    ], $email);
    $jobs[] = enqueue_job('meta', 'Lead', $eventId, $event, ['visitor_id' => $ctx['visitor_id']]);
}
// Klaviyo gets the lead even without ad-tracking consent: the visitor opted in to e-mail explicitly.
$jobs[] = enqueue_job('klaviyo', 'Lead', $eventId, [
    'email'      => $email,
    'country'    => $market['country'],
    'metric'     => 'Gelenk-Check requested',
    'event_id'   => $eventId,
    'properties' => array_filter([
        'breed'        => $ctx['breed'],
        'country'      => $market['country'],
        'language'     => $market['code'],
        'campaign'     => $ctx['utm']['utm_campaign'] ?? null,
        'utm_source'   => $ctx['utm']['utm_source'] ?? null,
        'source_page'  => $ctx['page'],
    ]),
], ['visitor_id' => $ctx['visitor_id']]);

respond_then_run(['ok' => true, 'event_id' => $eventId], $jobs);
