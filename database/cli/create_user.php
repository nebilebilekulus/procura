<?php
declare(strict_types=1);

use Procura\Core\Database;

require dirname(__DIR__, 2) . '/app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--') && str_contains($argument, '=')) {
        [$key, $value] = explode('=', substr($argument, 2), 2);
        $options[$key] = $value;
    } elseif (str_starts_with($argument, '--')) {
        $options[substr($argument, 2)] = true;
    }
}

$required = ['email', 'name', 'organization', 'role'];
foreach ($required as $key) {
    if (!isset($options[$key]) || !is_string($options[$key]) || trim($options[$key]) === '') {
        fwrite(STDERR, "Missing required option --{$key}=VALUE\n");
        exit(2);
    }
}

if (!isset($options['password-stdin'])) {
    fwrite(STDERR, "Password must be supplied through --password-stdin. Do not put passwords in command arguments.\n");
    exit(2);
}

$email = strtolower(trim($options['email']));
$name = trim($options['name']);
$organizationSlug = trim($options['organization']);
$roleCode = trim($options['role']);
$locationCode = isset($options['location']) ? strtoupper(trim($options['location'])) : null;
// Preserve intentional leading/trailing spaces in passwords; remove only
// the single line ending commonly added by echo or a terminal pipe.
$password = (string) stream_get_contents(STDIN);
if (str_ends_with($password, "\r\n")) {
    $password = substr($password, 0, -2);
} elseif (str_ends_with($password, "\n") || str_ends_with($password, "\r")) {
    $password = substr($password, 0, -1);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
    fwrite(STDERR, "Invalid email address.\n");
    exit(2);
}
if (strlen($name) < 2 || strlen($name) > 190) {
    fwrite(STDERR, "Name must contain between 2 and 190 characters.\n");
    exit(2);
}
if (strlen($password) < 14 || strlen($password) > 4096) {
    fwrite(STDERR, "Password must contain at least 14 characters.\n");
    exit(2);
}
if (!in_array($roleCode, ['employee', 'location_manager', 'procurement', 'org_admin'], true)) {
    fwrite(STDERR, "Unsupported pilot role.\n");
    exit(2);
}
if (in_array($roleCode, ['employee', 'location_manager'], true) && !$locationCode) {
    fwrite(STDERR, "Roles employee and location_manager require --location=LOCATION_CODE.\n");
    exit(2);
}

function uuidV4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

$db = Database::connection();
$db->beginTransaction();

try {
    $orgQuery = $db->prepare('SELECT id FROM organizations WHERE slug = :slug AND status = \'active\' LIMIT 1');
    $orgQuery->execute(['slug' => $organizationSlug]);
    $organizationId = $orgQuery->fetchColumn();
    if (!$organizationId) {
        throw new RuntimeException('Active organization not found.');
    }

    $roleQuery = $db->prepare('SELECT id FROM roles WHERE organization_id = :org AND code = :code LIMIT 1');
    $roleQuery->execute(['org' => $organizationId, 'code' => $roleCode]);
    $roleId = $roleQuery->fetchColumn();
    if (!$roleId) {
        throw new RuntimeException('Role not found. Apply the reviewed role seed first.');
    }

    $exists = $db->prepare('SELECT 1 FROM users WHERE email = :email LIMIT 1');
    $exists->execute(['email' => $email]);
    if ($exists->fetchColumn()) {
        throw new RuntimeException('A user with this email already exists.');
    }

    $userId = uuidV4();
    $membershipId = uuidV4();
    $insertUser = $db->prepare(
        'INSERT INTO users (id, email, password_hash, full_name, is_active, created_at, updated_at)
         VALUES (:id, :email, :hash, :name, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
    );
    $insertUser->execute([
        'id' => $userId,
        'email' => $email,
        'hash' => password_hash($password, PASSWORD_DEFAULT),
        'name' => $name,
    ]);

    $insertMembership = $db->prepare(
        'INSERT INTO memberships (id, organization_id, user_id, status, created_at, updated_at)
         VALUES (:id, :org, :user, \'active\', UTC_TIMESTAMP(), UTC_TIMESTAMP())'
    );
    $insertMembership->execute(['id' => $membershipId, 'org' => $organizationId, 'user' => $userId]);

    $insertRole = $db->prepare(
        'INSERT INTO membership_roles (organization_id, membership_id, role_id)
         VALUES (:org, :membership, :role)'
    );
    $insertRole->execute(['org' => $organizationId, 'membership' => $membershipId, 'role' => $roleId]);

    if ($locationCode !== null) {
        $locationQuery = $db->prepare(
            'SELECT id FROM locations WHERE organization_id = :org AND code = :code AND is_active = 1 LIMIT 1'
        );
        $locationQuery->execute(['org' => $organizationId, 'code' => $locationCode]);
        $locationId = $locationQuery->fetchColumn();
        if (!$locationId) {
            throw new RuntimeException('Active location not found in the selected organization.');
        }
        $locationIds = [$locationId];
    } else {
        $allLocations = $db->prepare(
            'SELECT id FROM locations WHERE organization_id = :org AND is_active = 1'
        );
        $allLocations->execute(['org' => $organizationId]);
        $locationIds = $allLocations->fetchAll(PDO::FETCH_COLUMN);
    }

    $accessInsert = $db->prepare(
        'INSERT INTO membership_location_access (organization_id, membership_id, location_id)
         VALUES (:org, :membership, :location)'
    );
    foreach ($locationIds as $locationId) {
        $accessInsert->execute([
            'org' => $organizationId,
            'membership' => $membershipId,
            'location' => $locationId,
        ]);
    }

    $db->commit();
    fwrite(STDOUT, "User created. User ID: {$userId}\n");
} catch (Throwable $exception) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "User creation failed: " . $exception->getMessage() . "\n");
    exit(1);
} finally {
    $password = '';
}
