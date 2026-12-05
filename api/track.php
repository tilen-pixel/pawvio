<?php
declare(strict_types=1);
// POST /api/track – logs the ad click (fbclid / gclid / UTM) once the visitor gave consent.
require __DIR__ . '/lib/bootstrap.php';
require_method('POST');
$in = json_in();
$ctx = tracking_context($in);
if (!$ctx['consent'] || ($in['type'] ?? '') !== 'click') json_out(['ok' => false], 400);
$fbclid = $ctx['fbc'] ? substr($ctx['fbc'], strpos($ctx['fbc'], '.', strpos($ctx['fbc'], '.', 3) + 1) + 1) : null;
log_event('click', $ctx, ['data' => ['landing_url' => clean($in['landing_url'] ?? null, 500, '/^[\w\-\/?=&%.:+]*$/'), 'fbclid' => $fbclid]]);
json_out(['ok' => true]);
