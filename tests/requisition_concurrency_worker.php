<?php
declare(strict_types=1);

use Procura\Core\Database;
use Procura\Requisitions\DuplicateDemandException;
use Procura\Requisitions\RequisitionService;

require dirname(__DIR__) . '/app/bootstrap.php';

if ($argc !== 8) {
    fwrite(STDERR, "Expected membership, organization, location, product, unit, quantity and ready-file arguments.\n");
    exit(2);
}

[, $membershipId, $organizationId, $locationId, $productId, $unitId, $quantity, $readyFile] = $argv;
$db = Database::connection();
file_put_contents($readyFile, (string) $db->query('SELECT CONNECTION_ID()')->fetchColumn());

try {
    (new RequisitionService())->create(
        $membershipId,
        $organizationId,
        $locationId,
        [['product_id' => $productId, 'quantity' => $quantity, 'unit_id' => $unitId]],
        'Concurrent duplicate requisition integration test'
    );
    echo "CREATED\n";
    exit(0);
} catch (DuplicateDemandException) {
    echo "REJECTED_DUPLICATE\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage() . "\n");
    exit(2);
}
