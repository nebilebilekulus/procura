<?php
declare(strict_types=1);

use Procura\Core\Config;

define('PROCURA_ROOT', dirname(__DIR__));

$composerAutoload = PROCURA_ROOT . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Procura\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = PROCURA_ROOT . '/app/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require $file;
    }
});

Config::load(PROCURA_ROOT . '/.env');

date_default_timezone_set(Config::get('APP_TIMEZONE', 'Europe/Belgrade') ?? 'Europe/Belgrade');

if (Config::bool('APP_DEBUG', false)) {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
} else {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
}
