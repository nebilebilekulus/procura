<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use Procura\Core\Database;

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);
    echo json_encode(['status' => 'ok', 'application' => 'PROCURA'], JSON_UNESCAPED_SLASHES);
    exit;
}

if ($path === '/health/database') {
    header('Content-Type: application/json; charset=utf-8');

    try {
        Database::connection()->query('SELECT 1');
        echo json_encode(['status' => 'ok', 'database' => 'connected']);
    } catch (Throwable $exception) {
        error_log('PROCURA database health check failed.');
        http_response_code(503);
        echo json_encode(['status' => 'unavailable']);
    }
    exit;
}

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="sr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PROCURA</title>
    <style>
        :root { color-scheme: light; font-family: system-ui, sans-serif; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f4f6f8; color: #17202a; }
        main { width: min(560px, calc(100% - 40px)); padding: 36px; background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; }
        h1 { margin: 0 0 8px; letter-spacing: .04em; }
        p { color: #52606d; line-height: 1.55; }
        small { color: #77818b; }
    </style>
</head>
<body>
<main>
    <h1>PROCURA</h1>
    <p>Osnova aplikacije je postavljena. Sledeći korak je instalacija baze, autentifikacija i prvi poslovni modul.</p>
    <small>Development foundation · v0.1</small>
</main>
</body>
</html>
