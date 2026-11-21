<?php
declare(strict_types=1);

/**
 * CLI-only migration runner.
 * Usage: php database/migrate.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use Procura\Core\Database;

$pdo = Database::connection();
$lockName = 'procura_schema_migrations';
$lock = $pdo->prepare('SELECT GET_LOCK(:name, 10)');
$lock->execute(['name' => $lockName]);

if ((int) $lock->fetchColumn() !== 1) {
    fwrite(STDERR, "Could not obtain migration lock.\n");
    exit(1);
}

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        migration VARCHAR(190) NOT NULL PRIMARY KEY,
        checksum CHAR(64) NOT NULL,
        applied_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $directory = __DIR__ . '/migrations';
    $files = glob($directory . '/*.sql') ?: [];
    sort($files, SORT_STRING);

    foreach ($files as $file) {
        $name = basename($file);
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException("Cannot read migration: {$name}");
        }

        $checksum = hash('sha256', $sql);
        $check = $pdo->prepare('SELECT checksum FROM schema_migrations WHERE migration = :migration');
        $check->execute(['migration' => $name]);
        $existing = $check->fetchColumn();

        if ($existing !== false) {
            if (!hash_equals((string) $existing, $checksum)) {
                throw new RuntimeException("Applied migration checksum changed: {$name}. Do not edit applied migrations.");
            }
            echo "SKIP {$name}\n";
            continue;
        }

        echo "APPLY {$name}\n";
        $statements = splitSqlStatements($sql);
        foreach ($statements as $statement) {
            $trimmed = trim($statement);
            if ($trimmed !== '') {
                $pdo->exec($trimmed);
            }
        }

        $insert = $pdo->prepare('INSERT INTO schema_migrations (migration, checksum, applied_at) VALUES (:migration, :checksum, UTC_TIMESTAMP())');
        $insert->execute(['migration' => $name, 'checksum' => $checksum]);
        echo "DONE {$name}\n";
    }

    echo "Migrations complete.\n";
} finally {
    $release = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
    $release->execute(['name' => $lockName]);
}

/**
 * Split SQL at semicolons outside quoted strings and comments.
 * Delimiter directives and stored routines are intentionally unsupported.
 */
function splitSqlStatements(string $sql): array
{
    $statements = [];
    $buffer = '';
    $length = strlen($sql);
    $quote = null;
    $lineComment = false;
    $blockComment = false;

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';

        if ($lineComment) {
            if ($char === "\n") {
                $lineComment = false;
                $buffer .= "\n";
            }
            continue;
        }

        if ($blockComment) {
            if ($char === '*' && $next === '/') {
                $blockComment = false;
                $i++;
            }
            continue;
        }

        if ($quote !== null) {
            $buffer .= $char;
            if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
                $buffer .= $sql[++$i];
                continue;
            }
            if ($char === $quote) {
                if ($next === $quote) {
                    $buffer .= $sql[++$i];
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        if ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) {
            $lineComment = true;
            $i++;
            continue;
        }
        if ($char === '#') {
            $lineComment = true;
            continue;
        }
        if ($char === '/' && $next === '*') {
            $blockComment = true;
            $i++;
            continue;
        }
        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
            $buffer .= $char;
            continue;
        }
        if ($char === ';') {
            if (trim($buffer) !== '') {
                $statements[] = $buffer;
            }
            $buffer = '';
            continue;
        }
        $buffer .= $char;
    }

    if ($quote !== null || $blockComment) {
        throw new RuntimeException('Unterminated quote or block comment in migration.');
    }
    if (trim($buffer) !== '') {
        $statements[] = $buffer;
    }
    return $statements;
}
