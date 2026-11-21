<?php
declare(strict_types=1);

namespace Procura\Catalog;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Database;
use RuntimeException;
use Throwable;

final class CatalogImportService
{
    private const SHEET = 'ARTIKLI';
    private const HEADERS = [
        'ID artikla',
        'Naziv artikla (latinica)',
        'Kategorija',
        'Dobavljač iz izvora',
        'Jedinica mere',
        'Aktivan',
        'Napomena za proveru',
    ];

    public function stageXlsx(
        string $membershipId,
        string $organizationId,
        string $temporaryPath,
        string $originalFilename
    ): string {
        $this->authorize($membershipId, $organizationId);
        if (!is_file($temporaryPath) || !is_readable($temporaryPath)) {
            throw new InvalidArgumentException('Uploaded workbook is not readable.');
        }
        if (strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new InvalidArgumentException('Only .xlsx workbooks are accepted.');
        }
        if (filesize($temporaryPath) > 10 * 1024 * 1024) {
            throw new InvalidArgumentException('Workbook exceeds the 10 MB upload limit.');
        }

        $reader = IOFactory::createReaderForFile($temporaryPath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($temporaryPath);
        $sheet = $spreadsheet->getSheetByName(self::SHEET);
        if ($sheet === null) {
            throw new InvalidArgumentException('Workbook must contain an ARTIKLI worksheet.');
        }

        $headerMap = [];
        foreach ($sheet->getRowIterator(1, 1) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $value = trim((string) $cell->getFormattedValue());
                if ($value !== '') {
                    $headerMap[$value] = $cell->getColumn();
                }
            }
        }
        foreach (self::HEADERS as $header) {
            if (!isset($headerMap[$header])) {
                throw new InvalidArgumentException('Missing required ARTIKLI column: ' . $header);
            }
        }

        $batchId = self::uuid();
        $sourceHash = hash_file('sha256', $temporaryPath);
        if ($sourceHash === false) {
            throw new RuntimeException('Could not calculate workbook checksum.');
        }

        $storage = PROCURA_ROOT . '/storage/imports/' . $organizationId;
        if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
            throw new RuntimeException('Private import storage is unavailable.');
        }
        $storedPath = $storage . '/' . $batchId . '.xlsx';
        if (!copy($temporaryPath, $storedPath)) {
            throw new RuntimeException('Could not preserve the uploaded workbook.');
        }
        chmod($storedPath, 0600);

        $db = Database::connection();
        try {
            $db->beginTransaction();
            $insertBatch = $db->prepare(
                'INSERT INTO catalog_import_batches
                 (id, organization_id, uploaded_by_membership_id, source_filename, source_sha256,
                  source_sheet, status, version, created_at)
                 VALUES (:id, :organization_id, :membership_id, :filename, :sha256,
                         :sheet, \'staged\', 1, UTC_TIMESTAMP())'
            );
            $insertBatch->execute([
                'id' => $batchId,
                'organization_id' => $organizationId,
                'membership_id' => $membershipId,
                'filename' => self::safeFilename($originalFilename),
                'sha256' => $sourceHash,
                'sheet' => self::SHEET,
            ]);

            $referenceData = $this->loadReferenceData($organizationId);
            $seenIds = [];
            $seenNames = [];
            $total = $valid = $warnings = $blocked = 0;
            $insertRow = $db->prepare(
                'INSERT INTO catalog_import_rows
                 (id, organization_id, batch_id, source_sheet, source_row_number, source_id,
                  original_data, normalized_data, validation_messages, status, created_at)
                 VALUES (:id, :organization_id, :batch_id, :sheet, :row_number, :source_id,
                         :original, :normalized, :messages, :status, UTC_TIMESTAMP())'
            );

            $lastRow = $sheet->getHighestDataRow();
            if ($lastRow > 10002) {
                throw new InvalidArgumentException('ARTIKLI worksheet exceeds the 10,000-row import limit.');
            }
            for ($rowNumber = 2; $rowNumber <= $lastRow; $rowNumber++) {
                $original = [];
                foreach (self::HEADERS as $header) {
                    $original[$header] = $sheet->getCell($headerMap[$header] . $rowNumber)->getFormattedValue();
                }
                if (count(array_filter($original, static fn ($value): bool => trim((string) $value) !== '')) === 0) {
                    continue;
                }

                $normalized = [];
                foreach ($original as $key => $value) {
                    $normalized[$key] = trim((string) $value);
                }
                $sourceId = $normalized['ID artikla'] !== '' ? $normalized['ID artikla'] : null;
                $name = $normalized['Naziv artikla (latinica)'];
                $category = $normalized['Kategorija'];
                $supplier = $normalized['Dobavljač iz izvora'];
                $unit = $normalized['Jedinica mere'];
                $messages = [];
                $status = 'valid';

                if ($sourceId === null) {
                    $messages[] = ['severity' => 'error', 'code' => 'missing_source_id', 'message' => 'Nedostaje izvorni ID artikla.'];
                }
                $activeValue = self::fold($normalized['Aktivan']);
                if (!in_array($activeValue, ['1', '0', 'da', 'ne', 'true', 'false', 'yes', 'no', 'aktivno', 'neaktivno'], true)) {
                    $messages[] = ['severity' => 'warning', 'code' => 'unrecognized_active_flag', 'message' => 'Vrednost polja Aktivan nije prepoznata; potrebna je ručna provera.'];
                }
                if ($name === '') {
                    $messages[] = ['severity' => 'error', 'code' => 'missing_name', 'message' => 'Nedostaje naziv artikla.'];
                }
                if (function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') > 190 : strlen($name) > 190) {
                    $messages[] = ['severity' => 'error', 'code' => 'name_too_long', 'message' => 'Naziv artikla prelazi 190 znakova.'];
                }
                if ($unit === '') {
                    $messages[] = ['severity' => 'error', 'code' => 'missing_unit', 'message' => 'Nedostaje jedinica mere; uvoz je blokiran dok se ne odredi.'];
                } elseif (!$this->hasExactUnit($unit, $referenceData['units'])) {
                    $messages[] = ['severity' => 'error', 'code' => 'unknown_unit', 'message' => 'Jedinica mere nije pronađena u šifarniku; potrebno je eksplicitno mapiranje.'];
                }
                if ($category !== '' && !$this->hasExactValue($category, $referenceData['categories'])) {
                    $messages[] = ['severity' => 'error', 'code' => 'unknown_category', 'message' => 'Kategorija nije pronađena u aktivnom šifarniku.'];
                }
                if ($supplier !== '' && !$this->hasExactValue($supplier, $referenceData['suppliers'])) {
                    $messages[] = ['severity' => 'warning', 'code' => 'unresolved_supplier', 'message' => 'Dobavljač iz izvora nije eksplicitno povezan sa dobavljačem u PROCURA-i.'];
                }
                if ($sourceId !== null) {
                    if (strlen($sourceId) > 80) {
                        $messages[] = ['severity' => 'error', 'code' => 'source_id_too_long', 'message' => 'ID artikla je duži od dozvoljene šifre proizvoda (80 znakova).'];
                    }
                    if (isset($seenIds[self::fold($sourceId)])) {
                        $messages[] = ['severity' => 'error', 'code' => 'duplicate_source_id', 'message' => 'ID artikla se ponavlja u ovom fajlu.'];
                    }
                    $seenIds[self::fold($sourceId)] = true;
                    if (isset($referenceData['skus'][$sourceId])) {
                        $messages[] = ['severity' => 'error', 'code' => 'existing_sku', 'message' => 'ID artikla već postoji kao šifra u aktivnom katalogu.'];
                    }
                }
                if ($name !== '') {
                    $nameKey = self::fold($name);
                    if (isset($seenNames[$nameKey])) {
                        $messages[] = ['severity' => 'error', 'code' => 'duplicate_name_in_file', 'message' => 'Naziv artikla se ponavlja u ovom fajlu.'];
                    }
                    $seenNames[$nameKey] = true;
                    if (isset($referenceData['names'][$nameKey])) {
                        $messages[] = ['severity' => 'error', 'code' => 'existing_name', 'message' => 'Artikal sa istim nazivom već postoji u aktivnom katalogu.'];
                    }
                }

                foreach ($messages as $message) {
                    if ($message['severity'] === 'error') { $status = 'blocked'; break; }
                    if ($message['severity'] === 'warning') { $status = 'warning'; }
                }
                $total++;
                if ($status === 'blocked') { $blocked++; }
                elseif ($status === 'warning') { $warnings++; }
                else { $valid++; }

                $insertRow->execute([
                    'id' => self::uuid(),
                    'organization_id' => $organizationId,
                    'batch_id' => $batchId,
                    'sheet' => self::SHEET,
                    'row_number' => $rowNumber,
                    'source_id' => $sourceId,
                    'original' => json_encode($original, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'normalized' => json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'messages' => json_encode($messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'status' => $status,
                ]);
            }

            if ($total === 0) {
                throw new InvalidArgumentException('ARTIKLI worksheet contains no data rows.');
            }

            $db->prepare(
                'UPDATE catalog_import_batches SET total_rows = :total, valid_rows = :valid,
                 warning_rows = :warnings, blocked_rows = :blocked,
                 status = \'validated\', validated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :organization_id'
            )->execute([
                'total' => $total, 'valid' => $valid, 'warnings' => $warnings,
                'blocked' => $blocked, 'id' => $batchId, 'organization_id' => $organizationId,
            ]);

            AuditLogger::record(
                $organizationId, $membershipId, 'catalog.import.staged',
                'catalog_import_batch', $batchId, null,
                ['filename' => basename($originalFilename), 'sha256' => $sourceHash,
                 'total' => $total, 'valid' => $valid, 'warnings' => $warnings, 'blocked' => $blocked]
            );
            $db->commit();
            $spreadsheet->disconnectWorksheets();
            return $batchId;
        } catch (Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            if (is_file($storedPath)) { unlink($storedPath); }
            throw $exception;
        }
    }

    public function listBatches(string $membershipId, string $organizationId): array
    {
        $this->authorize($membershipId, $organizationId);
        $query = Database::connection()->prepare(
            'SELECT id, source_filename, source_sha256, status, version, total_rows,
                    valid_rows, warning_rows, blocked_rows, created_at
             FROM catalog_import_batches WHERE organization_id = :organization_id
             ORDER BY created_at DESC LIMIT 50'
        );
        $query->execute(['organization_id' => $organizationId]);
        return $query->fetchAll();
    }

    public function getBatch(string $membershipId, string $organizationId, string $batchId): array
    {
        $this->authorize($membershipId, $organizationId);
        $db = Database::connection();
        $batch = $db->prepare(
            'SELECT id, source_filename, source_sha256, source_sheet, status, version,
                    total_rows, valid_rows, warning_rows, blocked_rows, created_at
             FROM catalog_import_batches WHERE id = :id AND organization_id = :organization_id'
        );
        $batch->execute(['id' => $batchId, 'organization_id' => $organizationId]);
        $result = $batch->fetch();
        if (!$result) { throw new InvalidArgumentException('Import batch not found.'); }

        $rows = $db->prepare(
            'SELECT source_row_number, source_id, original_data, normalized_data,
                    validation_messages, status
             FROM catalog_import_rows
             WHERE batch_id = :batch_id AND organization_id = :organization_id
             ORDER BY source_row_number ASC LIMIT 500'
        );
        $rows->execute(['batch_id' => $batchId, 'organization_id' => $organizationId]);
        $result['rows'] = $rows->fetchAll();
        return $result;
    }

    private function loadReferenceData(string $organizationId): array
    {
        $db = Database::connection();
        $units = $db->query('SELECT code, name, symbol FROM units_of_measure')->fetchAll();
        $categories = $db->prepare('SELECT name FROM product_categories WHERE organization_id = :org AND is_active = 1');
        $categories->execute(['org' => $organizationId]);
        $suppliers = $db->prepare('SELECT name FROM suppliers WHERE organization_id = :org AND is_active = 1');
        $suppliers->execute(['org' => $organizationId]);
        $products = $db->prepare('SELECT sku, name FROM products WHERE organization_id = :org');
        $products->execute(['org' => $organizationId]);
        $skus = $names = [];
        foreach ($products->fetchAll() as $product) {
            if ($product['sku'] !== null) { $skus[(string) $product['sku']] = true; }
            $names[self::fold((string) $product['name'])] = true;
        }
        return [
            'units' => $units,
            'categories' => array_column($categories->fetchAll(), 'name'),
            'suppliers' => array_column($suppliers->fetchAll(), 'name'),
            'skus' => $skus,
            'names' => $names,
        ];
    }

    private function hasExactUnit(string $value, array $units): bool
    {
        foreach ($units as $unit) {
            if ($value === $unit['code'] || $value === $unit['name'] || $value === $unit['symbol']) { return true; }
        }
        return false;
    }

    private function hasExactValue(string $value, array $values): bool
    {
        foreach ($values as $candidate) {
            if (self::fold($value) === self::fold((string) $candidate)) { return true; }
        }
        return false;
    }

    private static function fold(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower(trim($value), 'UTF-8') : strtolower(trim($value));
    }

    private function authorize(string $membershipId, string $organizationId): void
    {
        if (!Authorization::allows($membershipId, $organizationId, 'catalog.manage')) {
            throw new RuntimeException('You are not authorized to import the catalog.');
        }
    }

    private static function safeFilename(string $filename): string
    {
        $name = basename($filename);
        if (function_exists('mb_substr')) {
            return mb_substr($name, 0, 255, 'UTF-8');
        }
        return substr($name, 0, 255);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4),
            substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
