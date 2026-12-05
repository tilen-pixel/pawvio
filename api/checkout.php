<?php
declare(strict_types=1);
// POST /api/checkout – creates our order (PV-000123) and a Stripe Checkout Session.
// The order row carries fbc / fbp / gclid / UTM so the later Purchase can be attributed
// even if the visitor never returns to the thank-you page.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/orders.php';
require_method('POST');

$in = json_in();
$ctx = tracking_context($in);
$market = $ctx['market'] ? market_config($ctx['market']) : null;
if (!$market || !$ctx['breed'] || !is_file(PAWVIO_ROOT . '/breeds/' . $ctx['breed'] . '.json')) json_out(['error' => 'invalid'], 422);
$email = filter_var(trim((string) ($in['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: null;

$order = create_order($ctx, $email);
$oid = $order['order_id'];
$base = rtrim((string) config('site_url'), '/');
$success = "$base/{$market['code']}/{$market['thankYouPath']}/?order=$oid&session_id={CHECKOUT_SESSION_ID}";
$cancel = $base . ($ctx['page'] ?: "/{$market['code']}/") . '?checkout=cancelled';
$breed = json_decode((string) file_get_contents(PAWVIO_ROOT . '/breeds/' . $ctx['breed'] . '.json'), true);

if (config('stripe.mock')) {
    $sessionId = 'cs_mock_' . bin2hex(random_bytes(8));
    db()->prepare('UPDATE orders SET stripe_session_id=? WHERE order_id=?')->execute([$sessionId, $oid]);
    log_event('checkout', $ctx, ['order_id' => $oid, 'data' => ['stripe_session' => $sessionId, 'mock' => true]]);
    json_out(['url' => "$base/api/mock-stripe?session=$sessionId", 'order_id' => $oid]);
}

try {
    $session = stripe_request('POST', 'checkout/sessions', [
        'mode' => 'payment',
        'client_reference_id' => $oid,
        'customer_email' => $email,
        'locale' => $market['code'],
        'line_items' => [[
            'quantity' => 1,
            'price_data' => [
                'currency' => strtolower($market['price']['currency']),
                'unit_amount' => $market['price']['amount'],
                'product_data' => ['name' => $market['ui']['productName'] . ' – ' . $breed['i18n'][$market['code']]['name']],
            ],
        ]],
        'success_url' => $success,
        'cancel_url' => $cancel,
        'metadata' => array_filter([
            'order_id' => $oid, 'breed' => $ctx['breed'], 'market' => $market['code'], 'visitor_id' => $ctx['visitor_id'],
            'fbc' => $ctx['fbc'], 'gclid' => $ctx['gclid'], 'utm_campaign' => $ctx['utm']['utm_campaign'] ?? null, 'utm_source' => $ctx['utm']['utm_source'] ?? null,
        ]),
        'payment_intent_data' => ['metadata' => ['order_id' => $oid]],
    ]);
} catch (Throwable $e) {
    error_log('[pawvio] checkout: ' . $e->getMessage());
    json_out(['error' => 'stripe'], 502);
}
db()->prepare('UPDATE orders SET stripe_session_id=? WHERE order_id=?')->execute([$session['id'], $oid]);
log_event('checkout', $ctx, ['order_id' => $oid, 'data' => ['stripe_session' => $session['id']]]);
json_out(['url' => $session['url'], 'order_id' => $oid]);
