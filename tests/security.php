<?php
declare(strict_types=1);

use Procura\Core\Config;
use Procura\Core\Csrf;
use Procura\Core\Session;

require dirname(__DIR__) . '/app/bootstrap.php';

$checks = [];
$tempConfig = tempnam(sys_get_temp_dir(), 'procura-config-');
if ($tempConfig === false) {
    fwrite(STDERR, "Could not create temporary config file.\n");
    exit(1);
}

file_put_contents($tempConfig, "APP_NAME=PROCURA\nDB_PASSWORD='a=b;#c'\nAPP_DEBUG=false\n");
Config::load($tempConfig);
$checks['dotenv_preserves_special_password_characters'] = Config::get('DB_PASSWORD') === 'a=b;#c';
$checks['boolean_config'] = Config::bool('APP_DEBUG', true) === false;
unlink($tempConfig);

Session::start();
$token = Csrf::token();
$checks['csrf_accepts_issued_token'] = Csrf::verify($token);
$checks['csrf_rejects_wrong_token'] = !Csrf::verify(str_repeat('0', 64));
$rotated = Csrf::rotate();
$checks['csrf_rotation_invalidates_old_token'] = !Csrf::verify($token) && Csrf::verify($rotated);
$oldSessionId = session_id();
Session::regenerate();
$checks['session_id_regenerated'] = session_id() !== $oldSessionId;
Session::destroy();

$failed = array_filter($checks, static fn (bool $passed): bool => !$passed);
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}

exit($failed === [] ? 0 : 1);
