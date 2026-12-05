<?php
declare(strict_types=1);
// Retries pending CAPI / Klaviyo jobs. Run every minute:
//   CLI:  php /path/to/api/cron.php
//   HTTP: https://pawvio.pixel-aura.si/api/cron?key=<cron_key>   (for hosts with URL-only cron)
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/jobs.php';

if (PHP_SAPI !== 'cli') {
    $key = (string) config('cron_key');
    if ($key === '' || !hash_equals($key, (string) ($_GET['key'] ?? ''))) json_out(['error' => 'forbidden'], 403);
}
$n = run_due_jobs(100);
$msg = ['processed' => $n, 'at' => now()];
if (PHP_SAPI === 'cli') { echo json_encode($msg), PHP_EOL; exit; }
json_out($msg);
