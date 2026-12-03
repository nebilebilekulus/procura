<?php
declare(strict_types=1);

use Procura\\Core\\Database;
use Procura\\Purchasing\\PurchaseOrderService;

require dirname(__DIR__) . '/app/bootstrap.php';

if ($argc !== 9) {
    fwrite(STDERR, "Expected membership, organization, supplier, product, unit, demand, quantity and ready-file arguments.\\n");
    exit(2);
}

[, $membershipId, $organizationId, $supplierId, $productId, $unitId, $requisitionItemId, $quantity, $readyFile] = $argv;
$db = Database::connection();
file_put_contents($readyFile, (string) $db->query('SELECT CONNECTION_ID()')->fetchColumn());

try {
    (new PurchaseOrderService())->createDraft(
        $membershipId,
        $organizationId,
        $supplierId,
        [[
            'product_id' => $productId,
            'quantity' => $quantity,
            'unit_id' => $unitId,
            'allocations' => [[
                'requisition_item_id' => $requisitionItemId,
                'quantity' => $quantity,
            ]],
        ]],
        'Concurrent reservation integration test'
    );
    echo "CREATED\\n";
    exit(0);
} catch (InvalidArgumentException $exception) {
    echo "REJECTED\\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage() . "\\n");
    exit(2);
}
