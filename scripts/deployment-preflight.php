<?php
declare(strict_types=1);

/**
 * Read-only deployment preflight.
 *
 * Run from a release root:
 *   php scripts/deployment-preflight.php --package-only
 *   php scripts/deployment-preflight.php --database
 *
 * --package-only validates the extracted package, its integrity manifest,
 * Composer autoloading and every Procura class imported by public/index.php.
 * --database additionally verifies that the target database migration ledger
 * exactly matches the migrations shipped with this release. It never applies
 * migrations or changes application data.
 */

$root = dirname(__DIR__);
$isHttp = PHP_SAPI !== 'cli';

if ($isHttp) {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'GET') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="sr"><meta charset="utf-8"><title>PROCURA deployment preflight</title><body><h1>PROCURA deployment preflight</h1><p>Read-only provera paketa, autoload-a i migracija baze.</p><form method="post"><label>Privremeni token <input type="password" name="token" required autocomplete="off"></label><button type="submit">Pokreni proveru</button></form></body></html>';
        exit;
    }
    if ($method !== 'POST') {
        http_response_code(405);
        exit;
    }
    try {
        require_once $root . '/app/Core/CodedRuntimeException.php';
        require_once $root . '/app/Core/Config.php';
        \Procura\Core\Config::load($root . '/.env');
        $expectedToken = \Procura\Core\Config::get('APP_DEPLOYMENT_PREFLIGHT_TOKEN');
    } catch (Throwable $exception) {
        http_response_code(404);
        exit;
    }
    $providedToken = $_POST['token'] ?? '';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $isLoopback = preg_match('/^(?:127\\.0\\.0\\.1|localhost)(?::[0-9]+)?$/i', $host) === 1;
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    if ((!$isHttps && !$isLoopback) || !is_string($expectedToken) || strlen($expectedToken) < 32
        || !is_string($providedToken) || !hash_equals($expectedToken, $providedToken)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
    $mode = '--database';
} else {
    $mode = $argv[1] ?? '--package-only';
}

$fail = static function (string $message) use ($isHttp): never {
    $output = "DEPLOYMENT PREFLIGHT FAILED: {$message}\n";
    if ($isHttp) {
        http_response_code(500);
        echo $output;
    } else {
        fwrite(STDERR, $output);
    }
    exit(1);
};

$pass = static function (string $message) use ($isHttp): void {
    $output = "PASS {$message}\n";
    if ($isHttp) {
        echo $output;
    } else {
        fwrite(STDOUT, $output);
    }
};
if (!in_array($mode, ['--package-only', '--database'], true)) {
    $fail('Usage: php scripts/deployment-preflight.php --package-only|--database');
}

$requiredFiles = [
    'app/bootstrap.php',
    'app/Core/Config.php',
    'public/index.php',
    'database/migrate.php',
    'composer.json',
    'composer.lock',
    'vendor/autoload.php',
    '.env.example',
];

foreach ($requiredFiles as $relative) {
    if (!is_file($root . '/' . $relative) || !is_readable($root . '/' . $relative)) {
        $fail("Required release file is missing or unreadable: {$relative}");
    }
}
if (!is_dir($root . '/app') || !is_dir($root . '/database/migrations') || !is_dir($root . '/public') || !is_dir($root . '/storage')) {
    $fail('One or more required release directories are missing.');
}
$pass('required release files and directories exist');

if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 90000) {
    $fail('Deployment preflight requires PHP 8.4 or 8.5.');
}
$pass('supported PHP runtime: ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);

$manifestPath = $root . '/.procura-release-manifest.sha256';
$verifyManifest = $mode === '--package-only'
    || ($mode === '--database' && (is_file($manifestPath) || $isHttp));
if ($mode === '--package-only' && is_file($root . '/.env')) {
    $fail('A private .env file must not be embedded in the deployment artifact.');
}
if ($isHttp && !is_file($manifestPath)) {
    $fail('Release integrity manifest is missing.');
}

if ($verifyManifest) {
    if (!is_file($manifestPath) || !is_readable($manifestPath)) {
        $fail('Release integrity manifest is missing.');
    }

    $manifest = file($manifestPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($manifest) || $manifest === []) {
        $fail('Release integrity manifest is empty or unreadable.');
    }

    $expectedFiles = [];
    foreach ($manifest as $line) {
        if (!preg_match('/^([a-f0-9]{64})  (\.\/.+)$/', $line, $matches)) {
            $fail('Release integrity manifest contains an invalid entry.');
        }
        $relative = substr($matches[2], 2);
        if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/')) {
            $fail('Release integrity manifest contains an unsafe path.');
        }
        if (in_array($relative, ['.env', 'public/deployment-preflight.php'], true)
            || str_starts_with($relative, 'storage/imports/')
            || str_starts_with($relative, 'storage/product-images/')) {
            $fail('Private configuration, mutable storage data or temporary preflight endpoint must not be part of the release manifest.');
        }
        $path = $root . '/' . $relative;
        if (!is_file($path) || !is_readable($path)) {
            $fail("Manifest file is missing or unreadable: {$relative}");
        }
        $actualHash = hash_file('sha256', $path);
        if (!is_string($actualHash) || !hash_equals($matches[1], $actualHash)) {
            $fail("Release file checksum mismatch: {$relative}");
        }
        $expectedFiles[] = './' . $relative;
    }

    $actualFiles = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($root) + 1);
        if ($relative === '.procura-release-manifest.sha256'
            || ($mode === '--database' && $relative === '.env')
            || ($isHttp && $relative === 'public/deployment-preflight.php')
            || str_starts_with($relative, 'storage/imports/')
            || str_starts_with($relative, 'storage/product-images/')) {
            continue;
        }
        $actualFiles[] = './' . str_replace(DIRECTORY_SEPARATOR, '/', $relative);
    }
    sort($actualFiles, SORT_STRING);
    sort($expectedFiles, SORT_STRING);
    if ($actualFiles !== $expectedFiles) {
        $fail('Release contents do not exactly match the integrity manifest.');
    }
    $pass('release integrity manifest matches every packaged file');

    if (is_file($root . '/lang/sr/common.php') || is_file($root . '/lang/en/common.php')) {
        foreach (['lang/sr/common.php', 'lang/en/common.php'] as $relative) {
            if (!is_file($root . '/' . $relative)) {
                $fail("Translation catalogue is missing: {$relative}");
            }
        }
        $pass('Serbian and English translation catalogues are packaged');
    }
}

$temporaryEnv = $root . '/.env';
$createdTemporaryEnv = false;
if (!is_file($temporaryEnv)) {
    $written = file_put_contents(
        $temporaryEnv,
        "APP_ENV=testing\nAPP_DEBUG=false\nAPP_TIMEZONE=Europe/Belgrade\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=procura_preflight\nDB_USERNAME=preflight\nDB_PASSWORD=preflight\n"
    );
    if ($written === false) {
        $fail('Could not create a temporary environment file for the isolated bootstrap check.');
    }
    $createdTemporaryEnv = true;
}

try {
    require_once $root . '/app/bootstrap.php';

    $frontController = file_get_contents($root . '/public/index.php');
    if (!is_string($frontController)) {
        throw new RuntimeException('Could not read the public front controller.');
    }

    preg_match_all(
        '/^use\s+(Procura\\\\[A-Za-z0-9_\\\\]+)\s*;/m',
        $frontController,
        $imports
    );
    $classes = array_values(array_unique($imports[1] ?? []));
    if ($classes === []) {
        throw new RuntimeException('No Procura classes were discovered in the public front controller.');
    }

    foreach ($classes as $class) {
        if (!class_exists($class)) {
            throw new RuntimeException("Front-controller class cannot be autoloaded: {$class}");
        }
    }
    if (!class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
        throw new RuntimeException('Required PhpSpreadsheet dependency cannot be autoloaded.');
    }
    $pass('Composer and application autoload resolve all front-controller classes');

    if ($mode === '--database') {
        $migrationFiles = glob($root . '/database/migrations/*.sql') ?: [];
        sort($migrationFiles, SORT_STRING);
        if ($migrationFiles === []) {
            throw new RuntimeException('No SQL migration files are present in the release.');
        }

        $migrationChecksums = [];
        foreach ($migrationFiles as $index => $file) {
            $name = basename($file);
            if (!preg_match('/^(\\d{4})_[a-z0-9_]+\\.sql$/', $name, $versionMatch)
                || (int) $versionMatch[1] !== $index + 1) {
                throw new RuntimeException('Release migration sequence is missing, duplicated or incorrectly named at: ' . $name);
            }
            $checksum = hash_file('sha256', $file);
            if (!is_string($checksum)) {
                throw new RuntimeException("Could not calculate migration checksum: {$name}");
            }
            $migrationChecksums[$name] = $checksum;
        }

        try {
            $pdo = \Procura\Core\Database::connection();
            $rows = $pdo->query('SELECT migration, checksum FROM schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not read the target database schema_migrations ledger. Confirm the dedicated PROCURA database and migration history.');
        }

        foreach ($rows as $name => $checksum) {
            if (!isset($migrationChecksums[$name])) {
                throw new RuntimeException("Database contains an applied migration absent from this release: {$name}");
            }
            if (!hash_equals($migrationChecksums[$name], (string) $checksum)) {
                throw new RuntimeException("Applied migration checksum differs from this release: {$name}");
            }
        }

        $pending = array_values(array_diff(array_keys($migrationChecksums), array_keys($rows)));
        if ($pending !== []) {
            throw new RuntimeException('Database schema is behind this release. Pending migrations: ' . implode(', ', $pending));
        }
        $pass('database migration ledger exactly matches all release migrations');
    }
} catch (Throwable $exception) {
    $preflightError = $exception->getMessage();
} finally {
    if ($createdTemporaryEnv && is_file($temporaryEnv)) {
        unlink($temporaryEnv);
    }
}

if (isset($preflightError)) {
    $fail('Application bootstrap or autoload/database validation failed: ' . $preflightError);
}

$success = "Deployment preflight completed successfully. No migrations or application data were changed.\n";
if ($isHttp) {
    echo $success;
} else {
    fwrite(STDOUT, $success);
}
