<?php
declare(strict_types=1);

use Procura\Catalog\ProductMediaService;
use Procura\Core\Database;
use Procura\Core\Session;

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($requestPath === '/catalog/image') {
    require dirname(__DIR__) . '/public/index.php';
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
$secret = (string) getenv('PROCURA_TEST_MEDIA_SECRET');
if ($secret === '' || !hash_equals($secret, (string) ($_SERVER['HTTP_X_PROCURA_TEST_SECRET'] ?? ''))) {
    http_response_code(404);
    echo json_encode(['error' => 'Not found']);
    return;
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($requestPath === '/_test/session' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::start();
    $_SESSION['user_id'] = (string) ($_POST['user_id'] ?? '');
    $_SESSION['membership_id'] = (string) ($_POST['membership_id'] ?? '');
    $_SESSION['organization_id'] = (string) ($_POST['organization_id'] ?? '');
    echo json_encode(['session_id' => session_id()]);
    exit;
}
$membershipId = (string) ($_SERVER['HTTP_X_TEST_MEMBERSHIP'] ?? '');
$organizationId = (string) ($_SERVER['HTTP_X_TEST_ORGANIZATION'] ?? '');
$productId = (string) ($_POST['product_id'] ?? $_GET['product_id'] ?? '');
$media = new ProductMediaService();

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/_test/product-media-image') {
        $path = $media->authorizedImagePath($membershipId, $organizationId, $productId);
        echo json_encode(['image_exists' => $path !== null]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST'
        || parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/_test/product-media-update') {
        http_response_code(404);
        echo json_encode(['error' => 'Not found']);
        exit;
    }

    $db = Database::connection();
    $beforeQuery = $db->prepare(
        'SELECT image_path FROM products WHERE id = :id AND organization_id = :org'
    );
    $beforeQuery->execute(['id' => $productId, 'org' => $organizationId]);
    $previousPath = $beforeQuery->fetchColumn();
    $previousPath = is_string($previousPath) && $previousPath !== '' ? $previousPath : null;

    $media->update(
        $membershipId,
        $organizationId,
        $productId,
        isset($_FILES['image']) ? $_FILES['image'] : null,
        ($_POST['remove_image'] ?? '') === '1',
        isset($_POST['external_url']) ? (string) $_POST['external_url'] : null
    );

    $afterQuery = $db->prepare(
        'SELECT image_path FROM products WHERE id = :id AND organization_id = :org'
    );
    $afterQuery->execute(['id' => $productId, 'org' => $organizationId]);
    $storedPath = $afterQuery->fetchColumn();
    $storedPath = is_string($storedPath) && $storedPath !== '' ? $storedPath : null;
    $storage = (string) (getenv('PROCURA_ROOT') ?: dirname(__DIR__)) . '/storage/product-images';
    $previousFile = $previousPath !== null ? $storage . '/' . basename($previousPath) : null;
    $storedFile = $storedPath !== null ? $storage . '/' . basename($storedPath) : null;

    echo json_encode([
        'image_path' => $storedPath,
        'image_file_exists' => $storedFile !== null && is_file($storedFile),
        'previous_path' => $previousPath,
        'previous_file_exists' => $previousFile !== null && is_file($previousFile),
    ]);
} catch (InvalidArgumentException $exception) {
    http_response_code(422);
    echo json_encode(['error' => $exception->getMessage()]);
} catch (RuntimeException $exception) {
    http_response_code(403);
    echo json_encode(['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['error' => 'Test request failed: ' . $exception->getMessage()]);
}
