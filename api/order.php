<?php
declare(strict_types=1);
// GET /api/order?order=PV-…&session_id=cs_… – used by the thank-you page.
// Requires BOTH ids to match (nobody can enumerate orders). If the webhook has not arrived yet,
// asks Stripe directly and finalises the order – the Purchase never depends on a single path.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/orders.php';
require_method('GET');

$orderId = clean($_GET['order'] ?? null, 32, '/^PV-\d{6,}$/');
$sid = clean($_GET['session_id'] ?? null, 255, '/^cs_[\w]+$/');
$o = $orderId ? get_order($orderId) : null;
if (!$o || !$sid || !hash_equals((string) $o['stripe_session_id'], $sid)) json_out(['status' => 'not_found'], 404);

$jobs = [];
if ($o['status'] === 'pending' && !config('stripe.mock')) {
    try {
        $session = stripe_request('GET', 'checkout/sessions/' . rawurlencode($sid));
        $jobs = finalize_order($orderId, $session);
        $o = get_order($orderId);
    } catch (Throwable $e) {
        error_log('[pawvio] order poll: ' . $e->getMessage());
    }
}
$resp = ['status' => $o['status'], 'order_id' => $o['order_id'], 'value' => $o['amount'] / 100, 'currency' => $o['currency'], 'breed' => $o['breed']];
if ($jobs) respond_then_run($resp, $jobs);
json_out($resp);
