<?php
declare(strict_types=1);
// POST /api/track – logs the ad click (fbclid / gclid / UTM) once the visitor gave consent.
require __DIR__ . '/lib/bootstrap.php';
require_method('POST');
$in = json_in();
$ctx = tracking_context($in);
if (!$ctx['consent'] || ($in['type'] ?? '') !== 'click') json_out(['ok' => false], 400);
$fbclid = clean($in['fbclid'] ?? null, 255, '/^[\w\-]+$/');
// The _fbc we were sent must belong to THIS click. If not, keep the evidence instead of silently mis-attributing.
$fbcClid = $ctx['fbc'] ? implode('.', array_slice(explode('.', $ctx['fbc']), 3)) : null;
$data = ['landing_url' => clean($in['landing_url'] ?? null, 500, '/^[\w\-\/?=&%.:+]*$/'), 'fbclid' => $fbclid];
if ($fbclid && $fbcClid !== $fbclid) $data['fbc_mismatch'] = true;
log_event('click', $ctx, ['data' => $data]);
json_out(['ok' => true]);
