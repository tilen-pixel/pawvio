<?php
// Local dev router for `php -S` – mirrors public/.htaccess.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = __DIR__;
if (preg_match('#^/(config\.php|db/|api/lib/|markets/|breeds/)#', $path)) { http_response_code(403); exit; }
if (preg_match('#^/api/([a-z\-]+)/?$#', $path, $m) && is_file("$root/api/{$m[1]}.php")) { require "$root/api/{$m[1]}.php"; return true; }
if (preg_match('#^/admin/?$#', $path)) { require "$root/admin/index.php"; return true; }
if (str_ends_with($path, '/') && is_file($root . $path . 'index.html')) { header('Content-Type: text/html; charset=utf-8'); readfile($root . $path . 'index.html'); return true; }
if (!str_contains(basename($path), '.') && is_dir($root . $path)) { header('Location: ' . $path . '/', true, 301); return true; }
return false; // static file
