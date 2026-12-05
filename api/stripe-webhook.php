<?php
declare(strict_types=1);
// POST /api/stripe-webhook – checkout.session.completed => order paid => CAPI Purchase (event_id = order_id).
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/orders.php';
require_method('POST');

$payload = file_get_contents('php://input') ?: '';
$sig = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
if (!stripe_verify_signature($payload, $sig, (string) config('stripe.webhook_secret'))) json_out(['error' => 'bad signature'], 400);

$event = json_decode($payload, true);
$type = $event['type'] ?? '';
if (!in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) json_out(['ignored' => $type]);

$session = $event['data']['object'] ?? [];
$orderId = $session['client_reference_id'] ?? ($session['metadata']['order_id'] ?? null);
if (!$orderId || !get_order($orderId)) json_out(['error' => 'unknown order'], 404);

try {
    $jobs = finalize_order($orderId, $session);
} catch (Throwable $e) {
    error_log('[pawvio] webhook: ' . $e->getMessage());
    json_out(['error' => 'finalize failed'], 500); // Stripe retries
}
respond_then_run(['ok' => true, 'order_id' => $orderId], $jobs);
