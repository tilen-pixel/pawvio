<?php
declare(strict_types=1);

// Shared bootstrap for every endpoint: config, DB, JSON helpers.
// Plain PHP 8.1+, no Composer – runs on any shared host.

const PAWVIO_ROOT = __DIR__ . '/../..';

function config(?string $path = null): mixed
{
    static $cfg = null;
    if ($cfg === null) {
        $candidates = array_filter([
            getenv('PAWVIO_CONFIG') ?: null,
            PAWVIO_ROOT . '/../pawvio-config.php',   // outside the web root (preferred on the server)
            PAWVIO_ROOT . '/config.php',
        ]);
        foreach ($candidates as $file) {
            if (is_file($file)) { $cfg = require $file; break; }
        }
        if (!is_array($cfg)) {
            http_response_code(500);
            exit('config.php missing');
        }
    }
    if ($path === null) return $cfg;
    $v = $cfg;
    foreach (explode('.', $path) as $k) {
        if (!is_array($v) || !array_key_exists($k, $v)) return null;
        $v = $v[$k];
    }
    return $v;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = config('db.dsn');
    $pdo = new PDO($dsn, config('db.user'), config('db.pass'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if (str_starts_with($dsn, 'sqlite:')) {
        $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
        $has = $pdo->query("SELECT 1 FROM sqlite_master WHERE name='jobs'")->fetchColumn();
        if (!$has) $pdo->exec(file_get_contents(PAWVIO_ROOT . '/db/schema.sqlite.sql'));
    } elseif (str_starts_with($dsn, 'mysql:')) {
        // First request on a fresh database creates the tables (no phpMyAdmin step needed).
        $has = $pdo->query("SHOW TABLES LIKE 'jobs'")->fetchColumn();
        if (!$has) {
            foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', (string) file_get_contents(PAWVIO_ROOT . '/db/schema.mysql.sql'))))) as $stmt) $pdo->exec($stmt);
        }
    }
    return $pdo;
}

function now(int $offsetSeconds = 0): string
{
    return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
}

function insert(string $table, array $row): int
{
    $cols = array_keys($row);
    $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(',', $cols), implode(',', array_map(fn($c) => ':' . $c, $cols)));
    db()->prepare($sql)->execute($row);
    return (int) db()->lastInsertId();
}

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function json_in(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function require_method(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) json_out(['error' => 'method_not_allowed'], 405);
}

function client_ip(): string
{
    // NEOSERV sits behind no proxy for shared hosting; honour X-Forwarded-For only if present and valid.
    $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    $ip = trim(explode(',', $xff)[0]) ?: ($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

function user_agent(): string
{
    return substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512);
}

/** SHA-256 for Meta user_data: trimmed + lowercased first. */
function hash_pii(?string $v): ?string
{
    $v = $v === null ? '' : strtolower(trim($v));
    return $v === '' ? null : hash('sha256', $v);
}

function clean(?string $v, int $max = 255, string $pattern = '/^[\w.\-:\/@% ]*$/u'): ?string
{
    if ($v === null) return null;
    $v = trim($v);
    if ($v === '' || mb_strlen($v) > $max || !preg_match($pattern, $v)) return null;
    return $v;
}

/** Validated tracking context coming from the browser (see public/assets/pawvio.js ctx()). */
function tracking_context(array $in): array
{
    $consent = ($in['consent'] ?? false) === true;
    $utm = is_array($in['utm'] ?? null) ? $in['utm'] : [];
    $fbc = clean($in['fbc'] ?? null, 255, '/^fb\.\d\.\d{10,13}\.[\w\-]+$/');
    $fbp = clean($in['fbp'] ?? null, 255, '/^fb\.\d\.\d{10,13}\.\d+$/');
    return [
        'consent'    => $consent,
        'visitor_id' => clean($in['visitor_id'] ?? null, 64, '/^[a-f0-9\-]{8,64}$/i'),
        'market'     => clean($in['market'] ?? null, 8, '/^[a-z]{2}$/'),
        'breed'      => clean($in['breed'] ?? null, 64, '/^[a-z0-9\-]+$/'),
        'page'       => clean($in['page'] ?? null, 255, '#^/[\w\-/]*$#'),
        'fbc'        => $consent ? $fbc : null,
        'fbp'        => $consent ? $fbp : null,
        'gclid'      => $consent ? clean($in['gclid'] ?? null, 255, '/^[\w\-]+$/') : null,
        'utm'        => $consent ? array_filter(array_map(fn($v) => clean(is_string($v) ? $v : null, 128), array_intersect_key($utm, array_flip(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'])))) : [],
        'ip'         => client_ip(),
        'user_agent' => user_agent(),
    ];
}

function log_event(string $type, array $ctx, array $extra = []): int
{
    $utm = $ctx['utm'] ?? [];
    return insert('events', [
        'created_at'   => now(),
        'visitor_id'   => $ctx['visitor_id'] ?? null,
        'type'         => $type,
        'event_id'     => $extra['event_id'] ?? null,
        'order_id'     => $extra['order_id'] ?? null,
        'market'       => $ctx['market'] ?? null,
        'breed'        => $ctx['breed'] ?? null,
        'email_hash'   => $extra['email_hash'] ?? null,
        'fbc'          => $ctx['fbc'] ?? null,
        'fbp'          => $ctx['fbp'] ?? null,
        'gclid'        => $ctx['gclid'] ?? null,
        'utm_source'   => $utm['utm_source'] ?? null,
        'utm_medium'   => $utm['utm_medium'] ?? null,
        'utm_campaign' => $utm['utm_campaign'] ?? null,
        'utm_content'  => $utm['utm_content'] ?? null,
        'utm_term'     => $utm['utm_term'] ?? null,
        'page'         => $ctx['page'] ?? null,
        'consent'      => !empty($ctx['consent']) ? 1 : 0,
        'ip'           => $ctx['ip'] ?? null,
        'user_agent'   => $ctx['user_agent'] ?? null,
        'data'         => isset($extra['data']) ? json_encode($extra['data'], JSON_UNESCAPED_SLASHES) : null,
    ]);
}

function market_config(string $code): ?array
{
    $file = PAWVIO_ROOT . '/markets/' . basename($code) . '.json';
    return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
}

function http_json(string $method, string $url, array $headers, ?string $body, int $timeout = 10): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'body' => $res === false ? '' : (string) $res, 'error' => $err];
}
