<?php
declare(strict_types=1);
// Local stand-in for Stripe Checkout (config stripe.mock = true). Lets the whole funnel and the
// Playwright test run without a Stripe account. Disabled (404) when mock is off.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/orders.php';
if (!config('stripe.mock')) json_out(['error' => 'not_found'], 404);

$sid = clean($_GET['session'] ?? null, 64, '/^cs_mock_[a-f0-9]+$/');
$st = db()->prepare('SELECT * FROM orders WHERE stripe_session_id=?');
$st->execute([$sid]);
$o = $st->fetch();
if (!$o) json_out(['error' => 'not_found'], 404);
$m = market_config($o['market']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = filter_var($_POST['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: 'test@example.com';
    // Same shape as a real checkout.session object, routed through the same finalize_order().
    $jobs = finalize_order($o['order_id'], ['id' => $sid, 'payment_status' => 'paid', 'amount_total' => (int) $o['amount'], 'customer_details' => ['email' => $email], 'payment_intent' => 'pi_mock_' . bin2hex(random_bytes(6))]);
    run_due_jobs(10, $jobs);
    header('Location: ' . rtrim((string) config('site_url'), '/') . "/{$m['code']}/{$m['thankYouPath']}/?order={$o['order_id']}&session_id=$sid", true, 303);
    exit;
}
$price = number_format($o['amount'] / 100, 2, ',', '.') . ' €';
?><!doctype html><html lang="<?= htmlspecialchars($m['code']) ?>"><head><meta charset="utf-8"><title>Mock Checkout</title>
<style>body{font:16px system-ui;background:#f6f9fc;display:grid;place-items:center;min-height:100vh;margin:0}form{background:#fff;padding:32px;border-radius:12px;box-shadow:0 4px 20px #0001;width:340px}input,button{width:100%;padding:12px;margin:8px 0;font:inherit;border-radius:6px;border:1px solid #ccd}button{background:#635bff;color:#fff;border:0}</style></head>
<body><form method="post"><p><b>MOCK Stripe Checkout</b> · <?= htmlspecialchars($o['order_id']) ?></p><p><?= htmlspecialchars($price) ?></p>
<input name="email" type="email" value="<?= htmlspecialchars((string) $o['email']) ?>" placeholder="E-Mail" required>
<input value="4242 4242 4242 4242" readonly><button type="submit" data-testid="mock-pay">Pay</button></form></body></html>
