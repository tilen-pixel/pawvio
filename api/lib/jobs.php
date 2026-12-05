<?php
declare(strict_types=1);

// Outbound queue: Meta CAPI + Klaviyo.
// Every outbound call is a row in `jobs`. Endpoints enqueue and try once right after the response
// is flushed; api/cron.php retries failures with exponential backoff (1, 2, 4, 8 … min, max 8 attempts).

const JOB_MAX_ATTEMPTS = 8;

function enqueue_job(string $channel, string $eventName, ?string $eventId, array $payload, array $meta = []): ?int
{
    // Idempotent: the same (channel, event, event_id) is only queued once – a webhook retry
    // or a reload of the thank-you page cannot create a second Purchase.
    $exists = db()->prepare('SELECT id FROM jobs WHERE channel=? AND event_name=? AND event_id=?');
    $exists->execute([$channel, $eventName, $eventId]);
    if ($id = $exists->fetchColumn()) return (int) $id;
    try {
        return insert('jobs', [
            'created_at'      => now(),
            'channel'         => $channel,
            'event_name'      => $eventName,
            'event_id'        => $eventId,
            'order_id'        => $meta['order_id'] ?? null,
            'visitor_id'      => $meta['visitor_id'] ?? null,
            'payload'         => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'status'          => 'pending',
            'attempts'        => 0,
            'next_attempt_at' => now(),
        ]);
    } catch (PDOException $e) {
        return null; // lost a race on the unique key – the other request queued it
    }
}

/** Build a Meta CAPI server event. Same event_id as the browser Pixel event => Meta deduplicates. */
function capi_event(string $name, string $eventId, int $eventTime, array $ctx, array $customData, ?string $email = null, ?string $sourceUrl = null): array
{
    $user = array_filter([
        'em'                => ($h = hash_pii($email)) ? [$h] : null,
        'external_id'       => ($h = hash_pii($ctx['visitor_id'] ?? null)) ? [$h] : null,
        'country'           => ($h = hash_pii(isset($ctx['market']) ? (market_config($ctx['market'])['country'] ?? null) : null)) ? [$h] : null,
        'fbc'               => $ctx['fbc'] ?? null,
        'fbp'               => $ctx['fbp'] ?? null,
        'client_ip_address' => $ctx['ip'] ?? null,
        'client_user_agent' => $ctx['user_agent'] ?? null,
    ]);
    return [
        'event_name'       => $name,
        'event_time'       => $eventTime,
        'event_id'         => $eventId,
        'action_source'    => 'website',
        'event_source_url' => $sourceUrl ?? (rtrim((string) config('site_url'), '/') . ($ctx['page'] ?? '/')),
        'user_data'        => $user,
        'custom_data'      => $customData,
    ];
}

function process_job(array $job): array
{
    $payload = json_decode($job['payload'], true);
    if ($job['channel'] === 'meta') return send_meta($payload);
    if ($job['channel'] === 'klaviyo') return send_klaviyo($payload);
    return ['ok' => false, 'error' => 'unknown channel'];
}

function send_meta(array $event): array
{
    $token = (string) config('meta.access_token');
    $body = ['data' => [$event]];
    if ($code = config('meta.test_event_code')) $body['test_event_code'] = $code;
    if ($token === '') return ['ok' => true, 'dry_run' => true, 'response' => json_encode(['dry_run' => true, 'would_send' => $body])];

    $url = sprintf('https://graph.facebook.com/%s/%s/events?access_token=%s', config('meta.graph_version') ?: 'v26.0', rawurlencode((string) config('meta.pixel_id')), rawurlencode($token));
    $r = http_json('POST', $url, ['Content-Type: application/json'], json_encode($body));
    $ok = $r['code'] === 200 && str_contains($r['body'], 'events_received');
    return ['ok' => $ok, 'response' => $r['body'] ?: $r['error'], 'error' => $ok ? null : "HTTP {$r['code']} " . ($r['error'] ?: substr($r['body'], 0, 300)), 'retry' => $r['code'] === 0 || $r['code'] >= 500 || $r['code'] === 429];
}

/** Klaviyo: upsert profile with breed / country / campaign, then record a "Gelenk-Check requested" event. */
function send_klaviyo(array $p): array
{
    $key = (string) config('klaviyo.private_key');
    if ($key === '') return ['ok' => true, 'dry_run' => true, 'response' => json_encode(['dry_run' => true, 'would_send' => $p])];
    $headers = [
        'Authorization: Klaviyo-API-Key ' . $key,
        'revision: ' . (config('klaviyo.revision') ?: '2026-10-15'),
        'Content-Type: application/vnd.api+json',
        'Accept: application/vnd.api+json',
    ];
    $profile = ['data' => ['type' => 'profile', 'attributes' => [
        'email'      => $p['email'],
        'location'   => ['country' => $p['country']],
        'properties' => $p['properties'],
    ]]];
    $r = http_json('POST', 'https://a.klaviyo.com/api/profile-import', $headers, json_encode($profile));
    if ($r['code'] < 200 || $r['code'] >= 300) {
        return ['ok' => false, 'response' => $r['body'], 'error' => "profile-import HTTP {$r['code']} " . substr($r['body'] ?: $r['error'], 0, 300), 'retry' => $r['code'] === 0 || $r['code'] >= 500 || $r['code'] === 429];
    }
    $event = ['data' => ['type' => 'event', 'attributes' => [
        'properties' => $p['properties'] + ['event_id' => $p['event_id']],
        'metric'     => ['data' => ['type' => 'metric', 'attributes' => ['name' => $p['metric']]]],
        'profile'    => ['data' => ['type' => 'profile', 'attributes' => ['email' => $p['email']]]],
        'unique_id'  => $p['event_id'],
    ]]];
    $r2 = http_json('POST', 'https://a.klaviyo.com/api/events', $headers, json_encode($event));
    $ok = $r2['code'] >= 200 && $r2['code'] < 300;
    return ['ok' => $ok, 'response' => $r['body'] . "\n" . $r2['body'], 'error' => $ok ? null : "events HTTP {$r2['code']}", 'retry' => $r2['code'] === 0 || $r2['code'] >= 500 || $r2['code'] === 429];
}

function run_job(array $job): array
{
    try {
        $res = process_job($job);
    } catch (Throwable $e) {
        $res = ['ok' => false, 'error' => $e->getMessage(), 'retry' => true];
    }
    $attempts = (int) $job['attempts'] + 1;
    if ($res['ok']) {
        $status = !empty($res['dry_run']) ? 'dry_run' : 'sent';
        db()->prepare('UPDATE jobs SET status=?, attempts=?, response=?, last_error=NULL, sent_at=? WHERE id=?')
            ->execute([$status, $attempts, substr((string) ($res['response'] ?? ''), 0, 4000), now(), $job['id']]);
    } else {
        $final = $attempts >= JOB_MAX_ATTEMPTS || empty($res['retry']);
        $delay = 60 * (2 ** ($attempts - 1)); // 1, 2, 4, 8 … minutes
        db()->prepare('UPDATE jobs SET status=?, attempts=?, response=?, last_error=?, next_attempt_at=? WHERE id=?')
            ->execute([$final ? 'failed' : 'pending', $attempts, substr((string) ($res['response'] ?? ''), 0, 4000), substr((string) $res['error'], 0, 1000), now($delay), $job['id']]);
    }
    return $res;
}

/** Run due jobs (cron) or a specific list (right after a request). */
function run_due_jobs(int $limit = 50, ?array $ids = null): int
{
    if ($ids !== null) {
        $ids = array_values(array_filter($ids));
        if (!$ids) return 0;
        $st = db()->prepare('SELECT * FROM jobs WHERE status=\'pending\' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
    } else {
        $st = db()->prepare('SELECT * FROM jobs WHERE status=\'pending\' AND next_attempt_at <= ? ORDER BY id LIMIT ' . (int) $limit);
        $st->execute([now()]);
    }
    $n = 0;
    foreach ($st->fetchAll() as $job) { run_job($job); $n++; }
    return $n;
}

/** Send the JSON response first, then process the given jobs – the visitor never waits for Meta/Klaviyo. */
function respond_then_run(array $response, array $jobIds): never
{
    ignore_user_abort(true);
    $body = json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    else { @ob_end_flush(); flush(); }
    if (getenv('PAWVIO_SYNC_JOBS') !== '0') run_due_jobs(10, $jobIds);
    exit;
}
