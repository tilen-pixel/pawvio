<?php
declare(strict_types=1);

require_once __DIR__ . '/jobs.php';

// ---------- Stripe (REST, no SDK) ----------

function stripe_request(string $method, string $path, array $params = []): array
{
    $key = (string) config('stripe.secret_key');
    $url = 'https://api.stripe.com/v1/' . ltrim($path, '/');
    $body = null;
    if ($method === 'GET' && $params) $url .= '?' . http_build_query($params);
    elseif ($params) $body = http_build_query($params);
    $r = http_json($method, $url, ['Authorization: Bearer ' . $key, 'Content-Type: application/x-www-form-urlencoded'], $body, 20);
    $data = json_decode($r['body'], true) ?: [];
    if ($r['code'] < 200 || $r['code'] >= 300) throw new RuntimeException('Stripe ' . $r['code'] . ': ' . ($data['error']['message'] ?? $r['error']));
    return $data;
}

/** Verify a Stripe-Signature header (t=…,v1=…) against the raw body. */
function stripe_verify_signature(string $payload, string $header, string $secret, int $tolerance = 300): bool
{
    $parts = [];
    foreach (explode(',', $header) as $kv) {
        [$k, $v] = array_pad(explode('=', trim($kv), 2), 2, '');
        $parts[$k][] = $v;
    }
    $t = (int) ($parts['t'][0] ?? 0);
    if (!$t || abs(time() - $t) > $tolerance) return false;
    $expected = hash_hmac('sha256', $t . '.' . $payload, $secret);
    foreach ($parts['v1'] ?? [] as $sig) if (hash_equals($expected, $sig)) return true;
    return false;
}

// ---------- orders ----------

function create_order(array $ctx, ?string $email): array
{
    $m = market_config($ctx['market'] ?? '') ?? throw new InvalidArgumentException('unknown market');
    $id = insert('orders', [
        'created_at' => now(), 'status' => 'pending',
        'visitor_id' => $ctx['visitor_id'], 'email' => $email,
        'market' => $m['code'], 'breed' => $ctx['breed'],
        'amount' => (int) $m['price']['amount'], 'currency' => $m['price']['currency'],
        'consent' => $ctx['consent'] ? 1 : 0,
        'fbc' => $ctx['fbc'], 'fbp' => $ctx['fbp'], 'gclid' => $ctx['gclid'],
        'utm' => $ctx['utm'] ? json_encode($ctx['utm']) : null,
        'ip' => $ctx['ip'], 'user_agent' => $ctx['user_agent'], 'page' => $ctx['page'],
    ]);
    $orderId = sprintf('PV-%06d', $id);
    db()->prepare('UPDATE orders SET order_id=? WHERE id=?')->execute([$orderId, $id]);
    return get_order($orderId);
}

function get_order(string $orderId): ?array
{
    $st = db()->prepare('SELECT * FROM orders WHERE order_id=?');
    $st->execute([$orderId]);
    return $st->fetch() ?: null;
}

function order_ctx(array $o): array
{
    return [
        'consent' => (bool) $o['consent'], 'visitor_id' => $o['visitor_id'], 'market' => $o['market'], 'breed' => $o['breed'],
        'page' => $o['page'], 'fbc' => $o['fbc'], 'fbp' => $o['fbp'], 'gclid' => $o['gclid'],
        'utm' => $o['utm'] ? json_decode($o['utm'], true) : [], 'ip' => $o['ip'], 'user_agent' => $o['user_agent'],
    ];
}

/**
 * Mark an order paid and queue CAPI Purchase (event_id = order_id).
 * Idempotent: called by the Stripe webhook AND by /api/order (thank-you page) – whichever comes first wins,
 * the second call is a no-op. Returns the job ids that were queued now.
 */
function finalize_order(string $orderId, array $session): array
{
    $o = get_order($orderId);
    if (!$o) throw new RuntimeException("order $orderId not found");
    if (($session['payment_status'] ?? '') !== 'paid') return [];
    if ((int) ($session['amount_total'] ?? -1) !== (int) $o['amount']) throw new RuntimeException('amount mismatch');

    $email = $session['customer_details']['email'] ?? $o['email'];
    $upd = db()->prepare("UPDATE orders SET status='paid', paid_at=?, email=?, stripe_payment_intent=? WHERE order_id=? AND status='pending'");
    $upd->execute([now(), $email, is_string($session['payment_intent'] ?? null) ? $session['payment_intent'] : null, $orderId]);
    if ($upd->rowCount() === 0) return []; // already paid by the other path

    $o = get_order($orderId);
    $ctx = order_ctx($o);
    log_event('purchase', $ctx, ['order_id' => $orderId, 'event_id' => $orderId, 'email_hash' => hash_pii($email), 'data' => ['amount' => $o['amount'], 'currency' => $o['currency'], 'stripe_session' => $session['id'] ?? null]]);

    $jobs = [];
    if ($o['consent']) {
        $m = market_config($o['market']);
        $event = capi_event('Purchase', $orderId, strtotime($o['paid_at'] . ' UTC'), $ctx, [
            'currency' => $o['currency'], 'value' => $o['amount'] / 100,
            'content_ids' => [$o['breed']], 'content_type' => 'product', 'num_items' => 1, 'order_id' => $orderId,
        ], $email, rtrim((string) config('site_url'), '/') . '/' . $o['market'] . '/' . $m['thankYouPath'] . '/');
        $jobs[] = enqueue_job('meta', 'Purchase', $orderId, $event, ['order_id' => $orderId, 'visitor_id' => $o['visitor_id']]);
    }
    return array_filter($jobs);
}
