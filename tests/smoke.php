<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use Procura\Core\Config;
use Procura\Core\Database;

$checks = [];
$checks['app_name'] = Config::get('APP_NAME') === 'PROCURA';
$checks['timezone'] = date_default_timezone_get() === 'Europe/Belgrade';
$checks['pdo_mysql'] = extension_loaded('pdo_mysql');

try {
    $value = Database::connection()->query('SELECT 1')->fetchColumn();
    $checks['database_connection'] = (int) $value === 1;
} catch (Throwable $exception) {
    $checks['database_connection'] = false;
    fwrite(STDERR, "Database smoke test failed. Check server logs; do not expose credentials.\n");
}

$failed = array_filter($checks, static fn (bool $passed): bool => !$passed);
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}

exit($failed === [] ? 0 : 1);
