<?php
declare(strict_types=1);
// /admin – Orders, Customer Journey (click → lead → checkout → purchase → CAPI) and the outbound queue.
require __DIR__ . '/../api/lib/bootstrap.php';
require __DIR__ . '/../api/lib/jobs.php';

session_name('pv_admin');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => ($_SERVER['HTTPS'] ?? '') === 'on']);
session_start();
header('X-Robots-Tag: noindex');

$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$self = strtok($_SERVER['REQUEST_URI'], '?');

if (isset($_GET['logout'])) { session_destroy(); header("Location: $self"); exit; }
if (empty($_SESSION['ok'])) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $hash = (string) config('admin.password_hash');
        $plain = (string) config('admin.password');
        $given = (string) ($_POST['password'] ?? '');
        if (($hash !== '' && password_verify($given, $hash)) || ($hash === '' && strlen($plain) >= 10 && hash_equals($plain, $given))) {
            session_regenerate_id(true);
            $_SESSION['ok'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            header("Location: $self"); exit;
        }
        usleep(500000);
        $err = 'Wrong password';
    }
    page('Login', '<form method="post" class="login"><h1>Pawvio admin</h1><input type="password" name="password" placeholder="Password" autofocus required><button>Sign in</button><p class="bad">' . $h($err) . '</p></form>');
    exit;
}

// Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
    if (($_POST['action'] ?? '') === 'run_jobs') {
        db()->exec("UPDATE jobs SET next_attempt_at='" . now() . "' WHERE status='pending'");
        run_due_jobs(100);
    }
    if (($_POST['action'] ?? '') === 'retry' && ctype_digit((string) ($_POST['id'] ?? ''))) {
        db()->prepare("UPDATE jobs SET status='pending', next_attempt_at=? WHERE id=?")->execute([now(), $_POST['id']]);
        run_due_jobs(1, [(int) $_POST['id']]);
    }
    header('Location: ' . $_SERVER['REQUEST_URI']); exit;
}
$csrf = $h($_SESSION['csrf']);

$view = $_GET['view'] ?? 'orders';

// Machine-readable journey (used by the Playwright test, handy for debugging too).
if ($view === 'journey' && ($_GET['format'] ?? '') === 'json' && !empty($_GET['visitor'])) {
    $ev = db()->prepare('SELECT * FROM events WHERE visitor_id=? ORDER BY id'); $ev->execute([$_GET['visitor']]);
    $jb = db()->prepare('SELECT id, channel, event_name, event_id, order_id, status, attempts, payload FROM jobs WHERE visitor_id=? ORDER BY id'); $jb->execute([$_GET['visitor']]);
    $jobs = array_map(fn($j) => ['payload' => json_decode($j['payload'], true)] + $j, $jb->fetchAll());
    $or = db()->prepare('SELECT order_id, status, amount, currency, fbc, gclid, utm, breed, market FROM orders WHERE visitor_id=? ORDER BY id'); $or->execute([$_GET['visitor']]);
    json_out(['events' => $ev->fetchAll(), 'jobs' => $jobs, 'orders' => $or->fetchAll()]);
}
$badge = fn(string $s) => '<span class="b b-' . $h($s) . '">' . $h($s) . '</span>';
$short = fn(?string $v, int $n = 18) => $v === null || $v === '' ? '<span class="mut">–</span>' : '<code title="' . $h($v) . '">' . $h(mb_strlen($v) > $n ? mb_substr($v, 0, $n) . '…' : $v) . '</code>';

ob_start();
if ($view === 'orders') {
    $rows = db()->query("SELECT o.*, (SELECT status FROM jobs j WHERE j.channel='meta' AND j.event_name='Purchase' AND j.event_id=o.order_id) AS capi
                         FROM orders o ORDER BY o.id DESC LIMIT 200")->fetchAll();
    $stats = db()->query("SELECT COUNT(*) n, SUM(CASE WHEN status='paid' THEN amount ELSE 0 END) rev, SUM(status='paid') paid FROM orders")->fetch();
    $leads = (int) db()->query("SELECT COUNT(*) FROM events WHERE type='lead'")->fetchColumn();
    $clicks = (int) db()->query("SELECT COUNT(*) FROM events WHERE type='click'")->fetchColumn();
    echo '<div class="kpis"><div><b>' . $clicks . '</b>ad clicks</div><div><b>' . $leads . '</b>leads</div><div><b>' . (int) $stats['paid'] . '</b>paid orders</div><div><b>' . number_format(((int) $stats['rev']) / 100, 2, ',', '.') . ' €</b>revenue</div></div>';
    echo '<table><tr><th>Order</th><th>Created</th><th>Status</th><th>Market</th><th>Breed</th><th>Amount</th><th>Campaign</th><th>fbc</th><th>gclid</th><th>CAPI Purchase</th><th></th></tr>';
    foreach ($rows as $o) {
        $utm = $o['utm'] ? json_decode($o['utm'], true) : [];
        echo '<tr><td><b>' . $h($o['order_id']) . '</b></td><td>' . $h($o['created_at']) . '</td><td>' . $badge($o['status']) . '</td><td>' . $h(strtoupper($o['market'])) . '</td><td>' . $h($o['breed']) . '</td><td>' . number_format($o['amount'] / 100, 2, ',', '.') . ' ' . $h($o['currency']) . '</td><td>' . $h($utm['utm_campaign'] ?? '') . '</td><td>' . $short($o['fbc']) . '</td><td>' . $short($o['gclid']) . '</td><td>' . ($o['capi'] ? $badge($o['capi']) : ($o['consent'] ? '<span class="mut">–</span>' : $badge('no_consent'))) . '</td><td>' . ($o['visitor_id'] ? '<a href="?view=journey&visitor=' . $h($o['visitor_id']) . '">journey →</a>' : '') . '</td></tr>';
    }
    echo '</table>';
} elseif ($view === 'journey') {
    $vid = (string) ($_GET['visitor'] ?? '');
    if ($vid === '') {
        $rows = db()->query("SELECT visitor_id, MIN(created_at) first_seen, MAX(created_at) last_seen, COUNT(*) n,
                                    SUM(CASE WHEN type='click' THEN 1 ELSE 0 END) c, SUM(CASE WHEN type='lead' THEN 1 ELSE 0 END) l, SUM(CASE WHEN type='purchase' THEN 1 ELSE 0 END) p,
                                    MAX(id) last_id
                             FROM events WHERE visitor_id IS NOT NULL GROUP BY visitor_id ORDER BY last_seen DESC LIMIT 200")->fetchAll();
        // breed / market / campaign of the visitor's LATEST event (one browser can click several ads)
        $last = db()->prepare('SELECT market, breed, utm_campaign FROM events WHERE id=?');
        foreach ($rows as &$r) { $last->execute([$r['last_id']]); $r += ($last->fetch() ?: []) + ['market' => '', 'breed' => '', 'utm_campaign' => '']; $r['campaign'] = $r['utm_campaign']; }
        unset($r);
        echo '<p class="mut">One row per browser (first-party <code>pv_vid</code> cookie, 365 days). Several ad clicks and orders from the same browser stay in one journey. Open a private window to start a new one.</p>';
        echo '<table><tr><th>Visitor</th><th>First seen</th><th>Last seen</th><th>Market</th><th>Breed</th><th>Campaign</th><th>Funnel</th><th></th></tr>';
        foreach ($rows as $r) {
            $f = ($r['c'] ? '🖱 ' . $r['c'] . '× click ' : '') . ($r['l'] ? '✉ ' . $r['l'] . '× lead ' : '') . ($r['p'] ? '💳 ' . $r['p'] . '× purchase' : '');
            echo '<tr><td>' . $short($r['visitor_id'], 13) . '</td><td>' . $h($r['first_seen']) . '</td><td>' . $h($r['last_seen']) . '</td><td>' . $h(strtoupper((string) $r['market'])) . '</td><td>' . $h($r['breed']) . '</td><td>' . $h($r['campaign']) . '</td><td>' . $h($f) . '</td><td><a href="?view=journey&visitor=' . $h($r['visitor_id']) . '">open →</a></td></tr>';
        }
        echo '</table>';
    } else {
        $ev = db()->prepare('SELECT * FROM events WHERE visitor_id=? ORDER BY id');
        $ev->execute([$vid]);
        $events = $ev->fetchAll();
        $jb = db()->prepare('SELECT * FROM jobs WHERE visitor_id=? ORDER BY id');
        $jb->execute([$vid]);
        $jobsByKey = [];
        foreach ($jb->fetchAll() as $j) $jobsByKey[$j['event_id']][] = $j;

        // Consistency checks – the same thing the Playwright test asserts, visible to marketing.
        // A visitor can click several ads; attribution follows the LAST click, so we check from there on.
        $lastClick = 0; $clicks = 0;
        foreach ($events as $i => $e) if ($e['type'] === 'click') { $lastClick = $i; $clicks++; }
        $tail = array_slice($events, $lastClick);
        $fbcs = array_values(array_unique(array_filter(array_column($tail, 'fbc'))));
        $tailKeys = array_filter(array_map(fn($e) => $e['type'] === 'purchase' ? $e['order_id'] : $e['event_id'], $tail));
        $capiFbcs = [];
        foreach ($tailKeys as $k) foreach ($jobsByKey[$k] ?? [] as $j) if ($j['channel'] === 'meta') { $p = json_decode($j['payload'], true); if (!empty($p['user_data']['fbc'])) $capiFbcs[] = $p['user_data']['fbc']; }
        $allFbc = array_unique(array_merge($fbcs, $capiFbcs));
        echo '<p><a href="?view=journey">← all visitors</a></p><h2>Visitor ' . $short($vid, 40) . '</h2>';
        echo '<div class="checks">';
        $scope = $clicks > 1 ? ' from the last of ' . $clicks . ' ad clicks' : '';
        echo count($allFbc) === 1 ? '<span class="b b-sent">✓ one fbc across click, lead, order and CAPI' . $h($scope) . '</span>' : (count($allFbc) === 0 ? '<span class="b b-pending">no fbc (no Meta click or no consent)</span>' : '<span class="b b-failed">✗ ' . count($allFbc) . ' different fbc values' . $h($scope) . '</span>');
        foreach ($events as $e) if ($e['type'] === 'click' && str_contains((string) $e['data'], 'fbc_mismatch')) { echo ' <span class="b b-failed">✗ click ' . $h($e['created_at']) . ': _fbc does not match its fbclid</span>'; }
        echo '</div><ol class="timeline">';
        $icons = ['click' => '🖱', 'lead' => '✉', 'checkout' => '🛒', 'purchase' => '💳'];
        foreach ($events as $e) {
            $data = $e['data'] ? json_decode($e['data'], true) : [];
            echo '<li><div class="ic">' . ($icons[$e['type']] ?? '•') . '</div><div><b>' . $h(ucfirst($e['type'])) . '</b> <span class="mut">' . $h($e['created_at']) . ' UTC · ' . $h($e['page']) . '</span><dl>';
            foreach (['event_id' => $e['event_id'], 'order_id' => $e['order_id'], 'fbc' => $e['fbc'], 'fbp' => $e['fbp'], 'gclid' => $e['gclid'], 'utm_source' => $e['utm_source'], 'utm_campaign' => $e['utm_campaign'], 'email (sha256)' => $e['email_hash'], 'consent' => $e['consent'] ? 'yes' : 'no'] as $k => $v) {
                if ($v !== null && $v !== '') echo '<dt>' . $h($k) . '</dt><dd>' . $short((string) $v, 60) . '</dd>';
            }
            if (!empty($data['landing_url'])) echo '<dt>landing</dt><dd>' . $short($data['landing_url'], 80) . '</dd>';
            echo '</dl>';
            $key = $e['type'] === 'purchase' ? $e['order_id'] : $e['event_id'];
            foreach ($jobsByKey[$key] ?? [] as $j) {
                $match = $j['event_id'] === $key ? '<span class="b b-sent">event_id match ✓</span>' : '<span class="b b-failed">event_id mismatch</span>';
                echo '<div class="job">→ ' . $h($j['channel'] === 'meta' ? 'Meta CAPI' : 'Klaviyo') . ' ' . $h($j['event_name']) . ' ' . $badge($j['status']) . ' ' . ($j['channel'] === 'meta' ? $match : '') . ' <span class="mut">attempts ' . (int) $j['attempts'] . ($j['sent_at'] ? ' · sent ' . $h($j['sent_at']) : '') . '</span>'
                    . ($j['last_error'] ? '<div class="bad">' . $h($j['last_error']) . '</div>' : '')
                    . '<details><summary>payload / response</summary><pre>' . $h(json_encode(json_decode($j['payload']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n\n" . $h($j['response']) . '</pre></details></div>';
            }
            echo '</div></li>';
        }
        echo '</ol>';
    }
} elseif ($view === 'jobs') {
    $rows = db()->query('SELECT * FROM jobs ORDER BY id DESC LIMIT 300')->fetchAll();
    echo '<form method="post" class="inline"><input type="hidden" name="csrf" value="' . $csrf . '"><button name="action" value="run_jobs">Run pending jobs now</button></form>';
    echo '<table><tr><th>#</th><th>Created</th><th>Channel</th><th>Event</th><th>event_id</th><th>Status</th><th>Attempts</th><th>Next try</th><th>Error</th><th></th></tr>';
    foreach ($rows as $j) {
        echo '<tr><td>' . (int) $j['id'] . '</td><td>' . $h($j['created_at']) . '</td><td>' . $h($j['channel']) . '</td><td>' . $h($j['event_name']) . '</td><td>' . $short($j['event_id'], 14) . '</td><td>' . $badge($j['status']) . '</td><td>' . (int) $j['attempts'] . '</td><td>' . ($j['status'] === 'pending' ? $h($j['next_attempt_at']) : '') . '</td><td class="bad">' . $h(mb_substr((string) $j['last_error'], 0, 80)) . '</td><td>'
            . ($j['status'] === 'failed' ? '<form method="post" class="inline"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="id" value="' . (int) $j['id'] . '"><button name="action" value="retry">retry</button></form>' : '')
            . ($j['visitor_id'] ? ' <a href="?view=journey&visitor=' . $h($j['visitor_id']) . '">journey</a>' : '') . '</td></tr>';
    }
    echo '</table>';
} elseif ($view === 'herd') {
    // Mini game: every sheep is a real tracking event from the last 7 days.
    $since = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
    $st = db()->prepare('SELECT type, order_id, event_id FROM events WHERE created_at >= ? ORDER BY id DESC LIMIT 24');
    $st->execute([$since]);
    $sheep = array_map(fn($e) => [
        'type' => $e['type'],
        'label' => $e['type'] === 'purchase' && $e['order_id'] ? 'Purchase ' . $e['order_id'] : ucfirst($e['type']),
    ], $st->fetchAll());
    echo '<h2 class="herd-title">Sheep pen</h2><p class="mut herd-sub">Every sheep is a real tracking event from the last 7 days (click, lead, checkout, purchase). '
        . 'You are the border collie: herd them through the gate so nothing runs around loose.</p>';
    echo '<div id="herd" data-events="' . $h(json_encode($sheep)) . '"><canvas aria-label="Herding game"></canvas>'
        . '<div class="herd-bar"><span data-hud></span><button type="button" data-again hidden>Play again</button></div></div>';
    echo '<script src="/assets/herd.js?v=' . $h(substr((string) @filemtime(__DIR__ . '/../assets/herd.js'), 0, 10)) . '" defer></script>';
}
$body = ob_get_clean();
$nav = '';
foreach (['orders' => 'Orders', 'journey' => 'Customer Journey', 'jobs' => 'CAPI / Klaviyo queue', 'herd' => 'Sheep pen'] as $k => $label) {
    $nav .= '<a href="?view=' . $k . '"' . ($view === $k ? ' class="on"' : '') . '>' . $label . '</a>';
}
$mode = config('meta.access_token') ? (config('meta.test_event_code') ? 'Meta: test events (' . $h(config('meta.test_event_code')) . ')' : 'Meta: LIVE') : 'Meta: dry run';
$mode .= ' · ' . (config('stripe.mock') ? 'Stripe: mock' : (str_starts_with((string) config('stripe.secret_key'), 'sk_test') ? 'Stripe: test mode' : 'Stripe: live'));
page('Admin', '<header><b>paw<span>vio</span> admin</b><nav>' . $nav . '</nav><span class="mut">' . $mode . '</span><a href="?logout=1">log out</a></header><main>' . $body . '</main>');

function page(string $title, string $body): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $title . ' · Pawvio</title><style>
    body{margin:0;font:14px/1.5 system-ui,sans-serif;background:#F7EFE3;color:#1d2420}
    header{display:flex;gap:20px;align-items:center;padding:14px 24px;background:#123029;color:#e8efe9}header b{font:700 1.2rem Georgia,serif}header b span{color:#D9822B}
    header nav{display:flex;gap:6px}header a{color:#e8efe9;text-decoration:none;padding:6px 12px;border-radius:99px}header a.on{background:#ffffff22}header .mut{margin-left:auto;color:#9fb5a9}
    main{padding:24px;max-width:1400px;margin:0 auto}
    table{width:100%;border-collapse:collapse;background:#fffdf9;border-radius:12px;overflow:hidden}th,td{padding:9px 10px;text-align:left;border-bottom:1px solid #eee4d4;vertical-align:top}th{background:#f1e4d1;font-weight:600}
    code{font-size:12px;background:#f1e4d1;padding:1px 5px;border-radius:4px}.mut{color:#7b867f}.bad{color:#b3261e}
    .b{display:inline-block;padding:1px 8px;border-radius:99px;font-size:12px;font-weight:600;background:#e7e7e7}.b-sent,.b-paid{background:#d5f0df;color:#14532d}.b-dry_run{background:#e3e8ff;color:#2b3a8f}.b-pending{background:#fdecc8;color:#7a4b00}.b-failed,.b-no_consent{background:#fbd5d2;color:#8a1c14}
    .kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:18px}.kpis div{background:#fffdf9;border-radius:12px;padding:16px}.kpis b{display:block;font:400 1.8rem Georgia,serif;color:#123029}
    .timeline{list-style:none;padding:0}.timeline li{display:flex;gap:14px;background:#fffdf9;border-radius:12px;padding:14px 16px;margin-bottom:10px}.ic{font-size:1.4rem}
    dl{display:grid;grid-template-columns:130px 1fr;gap:2px 10px;margin:8px 0}dt{color:#7b867f}dd{margin:0}
    .job{margin-top:8px;padding:8px 10px;background:#f7efe3;border-radius:8px}pre{white-space:pre-wrap;font-size:12px;max-height:340px;overflow:auto}
    .checks{margin:6px 0 14px}.inline{display:inline;margin:0 0 12px}button{background:#2E9B5B;color:#fff;border:0;border-radius:99px;padding:6px 14px;cursor:pointer}
    #herd{position:relative;background:#cfe2b0;border-radius:16px;overflow:hidden}#herd canvas{display:block;width:100%;touch-action:none;cursor:none}
    .herd-bar{display:flex;justify-content:space-between;align-items:center;padding:10px 14px;background:#123029;color:#e8efe9;font-weight:600}.herd-title{font:400 1.8rem Georgia,serif;margin:0 0 4px;color:#123029}.herd-sub{margin:0 0 14px;max-width:70ch}
    .login{max-width:320px;margin:15vh auto;background:#fffdf9;padding:28px;border-radius:16px;display:grid;gap:10px}.login input{padding:10px;border:1px solid #ddd;border-radius:8px}
    </style></head><body>' . $body . '</body></html>';
}
