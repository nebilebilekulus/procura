<?php
declare(strict_types=1);

namespace Procura\Core;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private static ?PDO $connection = null;

    /** Return true for InnoDB deadlocks and lock-wait timeouts that require a full transaction retry. */
    public static function isRetryableTransactionError(\Throwable $exception): bool
    {
        if (!$exception instanceof PDOException) {
            return false;
        }
        $driverCode = isset($exception->errorInfo[1]) ? (int) $exception->errorInfo[1] : 0;
        return (string) $exception->getCode() === '40001' || in_array($driverCode, [1205, 1213], true);
    }

    /** Small bounded jitter prevents competing transactions from immediately colliding again. */
    public static function pauseBeforeTransactionRetry(int $attempt): void
    {
        usleep(random_int(50000, 150000) * max(1, min($attempt, 3)));
    }

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $host = Config::get('DB_HOST', 'localhost');
        $port = Config::get('DB_PORT', '3306');
        $name = Config::get('DB_DATABASE');
        $user = Config::get('DB_USERNAME');
        $password = Config::get('DB_PASSWORD');

        if (!$name || !$user || $password === null) {
            throw new CodedRuntimeException('common.error.generic', 'Database configuration is incomplete.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $host,
            $port,
            $name
        );

        try {
            self::$connection = new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
        } catch (PDOException $exception) {
            // Never return connection details or credentials to the browser.
            error_log('PROCURA database connection failed: ' . $exception->getCode());
            throw new CodedRuntimeException('common.error.generic', 'Database connection is currently unavailable.');
        }

        return self::$connection;
    }
}
