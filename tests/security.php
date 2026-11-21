<?php
declare(strict_types=1);

use Procura\Core\Config;
use Procura\Core\Csrf;
use Procura\Core\Decimal;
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

$checks['decimal_normalizes_four_places'] = Decimal::format(Decimal::normalize('12.3')) === '12.3000';
$checks['decimal_adds_at_decimal_18_4_boundary'] = Decimal::add('99999999999999.9998', '0.0001') === '99999999999999.9999';
$checks['decimal_subtracts_without_float_rounding'] = Decimal::subtract('10000000000000.0001', '0.0002') === '9999999999999.9999';
$checks['decimal_compares_large_values_exactly'] = Decimal::compare('99999999999999.9998', '99999999999999.9999') < 0;
$overflowRejected = false;
try { Decimal::add('99999999999999.9999', '0.0001'); } catch (InvalidArgumentException) { $overflowRejected = true; }
$checks['decimal_rejects_overflow'] = $overflowRejected;
$floatRejected = false;
try { Decimal::normalize(0.1); } catch (InvalidArgumentException) { $floatRejected = true; }
$checks['decimal_rejects_binary_float_input'] = $floatRejected;
$precisionRejected = false;
try { Decimal::normalize('1.00001'); } catch (InvalidArgumentException) { $precisionRejected = true; }
$checks['decimal_rejects_excess_precision'] = $precisionRejected;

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
