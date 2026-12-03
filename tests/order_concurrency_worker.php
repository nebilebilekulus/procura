<?php
declare(strict_types=1);

use Procura\Core\Database;
use Procura\Purchasing\PurchaseOrderService;
use Procura\Receiving\DeliveryService;

require dirname(__DIR__) . '/app/bootstrap.php';

if ($argc !== 11) {
    fwrite(STDERR, "Expected mode, membership, organization, order, location, demand, PO item, unit, quantity and ready-file arguments.\n");
    exit(2);
}

[, $mode, $membershipId, $organizationId, $purchaseOrderId, $locationId, $demandItemId, $poItemId, $unitId, $quantity, $readyFile] = $argv;
$db = Database::connection();
file_put_contents($readyFile, (string) $db->query('SELECT CONNECTION_ID()')->fetchColumn());

try {
    if ($mode === 'cancel') {
        (new PurchaseOrderService())->cancel($membershipId, $organizationId, $purchaseOrderId);
    } elseif ($mode === 'receive') {
        (new DeliveryService())->receive(
            $membershipId,
            $organizationId,
            $purchaseOrderId,
            $locationId,
            [[
                'purchase_order_item_id' => $poItemId,
                'received_quantity' => $quantity,
                'unit_id' => $unitId,
                'allocations' => [[
                    'requisition_item_id' => $demandItemId,
                    'quantity' => $quantity,
                ]],
            ]],
            'CONCURRENT-' . strtoupper(bin2hex(random_bytes(3))), null, null, bin2hex(random_bytes(32))
        );
    } else {
        throw new InvalidArgumentException('Unknown concurrency test mode.');
    }
    echo "DONE\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage() . "\n");
    exit(2);
}
