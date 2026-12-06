<?php
declare(strict_types=1);

namespace Procura\Catalog;

use InvalidArgumentException;
use Procura\Core\CodedInvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Database;
use RuntimeException;
use Procura\Core\CodedRuntimeException;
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
            throw new CodedInvalidArgumentException('import.error.workbook_unreadable', 'Uploaded workbook is not readable.');
        }
        if (strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new CodedInvalidArgumentException('import.error.xlsx_only', 'Only .xlsx workbooks are accepted.');
        }
        if (filesize($temporaryPath) > 10 * 1024 * 1024) {
            throw new CodedInvalidArgumentException('import.error.file_too_large', 'Workbook exceeds the 10 MB upload limit.');
        }

        $reader = IOFactory::createReaderForFile($temporaryPath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($temporaryPath);
        $sheet = $spreadsheet->getSheetByName(self::SHEET);
        if ($sheet === null) {
            throw new CodedInvalidArgumentException('import.error.articles_sheet_required', 'Workbook must contain an ARTIKLI worksheet.');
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
                throw new CodedInvalidArgumentException('import.error.required_column', 'Missing required ARTIKLI column: ' . $header);
            }
        }

        $batchId = self::uuid();
        $sourceHash = hash_file('sha256', $temporaryPath);
        if ($sourceHash === false) {
            throw new CodedRuntimeException('common.error.generic', 'Could not calculate workbook checksum.');
        }

        $storage = PROCURA_ROOT . '/storage/imports/' . $organizationId;
        if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
            throw new CodedRuntimeException('common.error.generic', 'Private import storage is unavailable.');
        }
        $storedPath = $storage . '/' . $batchId . '.xlsx';
        if (!copy($temporaryPath, $storedPath)) {
            throw new CodedRuntimeException('common.error.generic', 'Could not preserve the uploaded workbook.');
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
                throw new CodedInvalidArgumentException('import.error.rows_limit', 'ARTIKLI worksheet exceeds the 10,000-row import limit.');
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
                throw new CodedInvalidArgumentException('import.error.no_data', 'ARTIKLI worksheet contains no data rows.');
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
        if (!$result) { throw new CodedInvalidArgumentException('import.error.batch_not_found', 'Import batch not found.'); }

        $rows = $db->prepare(
            'SELECT source_row_number, source_id, original_data, normalized_data,
                    validation_messages, status, mapped_category_id, category_resolved,
                    mapped_unit_id, mapped_supplier_id, supplier_resolution,
                    resolved_active, mapping_confirmed, applied_product_id
             FROM catalog_import_rows
             WHERE batch_id = :batch_id AND organization_id = :organization_id
             ORDER BY source_row_number ASC LIMIT 500'
        );
        $rows->execute(['batch_id' => $batchId, 'organization_id' => $organizationId]);
        $result['rows'] = $rows->fetchAll();
        return $result;
    }

    /**
     * Saves an explicit row decision. Every change invalidates any prior approval.
     * A blank category and a blank source supplier must be explicitly confirmed.
     */
    public function resolveRow(
        string $membershipId,
        string $organizationId,
        string $batchId,
        int $sourceRowNumber,
        ?string $categoryId,
        string $unitId,
        string $supplierResolution,
        ?string $supplierId,
        int $active,
        bool $categoryResolved
    ): void {
        $this->authorize($membershipId, $organizationId);
        if (!in_array($supplierResolution, ['linked', 'not_applicable'], true)
            || ($supplierResolution === 'linked' && $supplierId === null)
            || ($supplierResolution === 'not_applicable' && $supplierId !== null)
            || !in_array($active, [0, 1], true)
            || !$categoryResolved) {
            throw new CodedInvalidArgumentException('import.error.references_unresolved', 'All reference decisions must be explicitly resolved.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $batch = $db->prepare(
                'SELECT status FROM catalog_import_batches
                 WHERE id = :id AND organization_id = :org FOR UPDATE'
            );
            $batch->execute(['id' => $batchId, 'org' => $organizationId]);
            $batchStatus = $batch->fetchColumn();
            if ($batchStatus === false || in_array($batchStatus, ['applied', 'cancelled'], true)) {
                throw new CodedInvalidArgumentException('import.error.batch_not_editable', 'Import batch is not editable.');
            }

            $unit = $db->prepare('SELECT id FROM units_of_measure WHERE id = :id');
            $unit->execute(['id' => $unitId]);
            if ($unit->fetchColumn() === false) {
                throw new CodedInvalidArgumentException('import.error.unit_unavailable', 'Selected unit is not available.');
            }
            if ($categoryId !== null) {
                $category = $db->prepare(
                    'SELECT id FROM product_categories
                     WHERE id = :id AND organization_id = :org AND is_active = 1'
                );
                $category->execute(['id' => $categoryId, 'org' => $organizationId]);
                if ($category->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('import.error.category_inactive', 'Selected category is not active in this organization.');
                }
            }
            if ($supplierId !== null) {
                $supplier = $db->prepare(
                    'SELECT id FROM suppliers
                     WHERE id = :id AND organization_id = :org AND is_active = 1'
                );
                $supplier->execute(['id' => $supplierId, 'org' => $organizationId]);
                if ($supplier->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('import.error.supplier_inactive', 'Selected supplier is not active in this organization.');
                }
            }

            $find = $db->prepare(
                'SELECT id, status, validation_messages FROM catalog_import_rows
                 WHERE batch_id = :batch AND organization_id = :org
                   AND source_row_number = :row FOR UPDATE'
            );
            $find->execute(['batch' => $batchId, 'org' => $organizationId, 'row' => $sourceRowNumber]);
            $row = $find->fetch();
            if (!$row) {
                throw new CodedInvalidArgumentException('import.error.row_not_found', 'Source row not found.');
            }
            $messages = json_decode((string) $row['validation_messages'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($messages as $message) {
                if (($message['severity'] ?? '') === 'error'
                    && !in_array(($message['code'] ?? ''), ['unknown_unit', 'missing_unit', 'unknown_category'], true)) {
                    throw new CodedInvalidArgumentException('import.error.source_row_invalid', 'This row has a source-data error that must be corrected in the workbook before mapping.');
                }
            }

            $db->prepare(
                'UPDATE catalog_import_rows
                 SET mapped_category_id = :category, category_resolved = 1,
                     mapped_unit_id = :unit, mapped_supplier_id = :supplier, status = \'valid\',
                     supplier_resolution = :supplier_resolution, resolved_active = :active,
                     mapping_confirmed = 1
                 WHERE id = :id AND organization_id = :org'
            )->execute([
                'category' => $categoryId, 'unit' => $unitId, 'supplier' => $supplierId,
                'supplier_resolution' => $supplierResolution, 'active' => $active,
                'id' => $row['id'], 'org' => $organizationId,
            ]);

            $db->prepare(
                'UPDATE catalog_import_batches
                 SET version = version + 1, status = \'validated\',
                     approved_at = NULL, approved_by_membership_id = NULL, approved_version = NULL
                 WHERE id = :id AND organization_id = :org'
            )->execute(['id' => $batchId, 'org' => $organizationId]);
            $db->prepare(
                'UPDATE catalog_import_batches b
                 SET valid_rows = (SELECT COUNT(*) FROM catalog_import_rows r WHERE r.batch_id = b.id AND r.organization_id = b.organization_id AND r.status = \'valid\'),
                     warning_rows = (SELECT COUNT(*) FROM catalog_import_rows r WHERE r.batch_id = b.id AND r.organization_id = b.organization_id AND r.status = \'warning\'),
                     blocked_rows = (SELECT COUNT(*) FROM catalog_import_rows r WHERE r.batch_id = b.id AND r.organization_id = b.organization_id AND r.status = \'blocked\')
                 WHERE b.id = :id AND b.organization_id = :org'
            )->execute(['id' => $batchId, 'org' => $organizationId]);

            AuditLogger::record(
                $organizationId, $membershipId, 'catalog.import.row_resolved',
                'catalog_import_row', (string) $row['id'], null,
                ['source_row' => $sourceRowNumber, 'category_id' => $categoryId,
                 'unit_id' => $unitId, 'supplier_resolution' => $supplierResolution,
                 'supplier_id' => $supplierId, 'active' => $active]
            );
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    public function approveBatch(string $membershipId, string $organizationId, string $batchId, int $version): void
    {
        $this->authorize($membershipId, $organizationId);
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $batch = $db->prepare(
                'SELECT version, status FROM catalog_import_batches
                 WHERE id = :id AND organization_id = :org FOR UPDATE'
            );
            $batch->execute(['id' => $batchId, 'org' => $organizationId]);
            $record = $batch->fetch();
            if (!$record || (int) $record['version'] !== $version || $record['status'] !== 'validated') {
                throw new CodedInvalidArgumentException('import.error.batch_changed', 'Batch changed or is not ready for approval. Reload the preview.');
            }
            $check = $db->prepare(
                'SELECT COUNT(*) FROM catalog_import_rows
                 WHERE batch_id = :batch AND organization_id = :org
                   AND (status = \'blocked\' OR mapping_confirmed = 0
                        OR mapped_unit_id IS NULL OR category_resolved = 0
                        OR supplier_resolution = \'unresolved\' OR resolved_active IS NULL)'
            );
            $check->execute(['batch' => $batchId, 'org' => $organizationId]);
            if ((int) $check->fetchColumn() !== 0) {
                throw new CodedInvalidArgumentException('import.error.rows_unresolved', 'All rows must be unblocked and explicitly mapped before approval.');
            }
            $db->prepare(
                'UPDATE catalog_import_batches
                 SET status = \'approved\', approved_at = UTC_TIMESTAMP(),
                     approved_by_membership_id = :member, approved_version = version
                 WHERE id = :id AND organization_id = :org'
            )->execute(['member' => $membershipId, 'id' => $batchId, 'org' => $organizationId]);
            AuditLogger::record(
                $organizationId, $membershipId, 'catalog.import.approved',
                'catalog_import_batch', $batchId, ['version' => $version],
                ['version' => $version, 'status' => 'approved']
            );
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    public function applyBatch(string $membershipId, string $organizationId, string $batchId): int
    {
        $this->authorize($membershipId, $organizationId);
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $batchQuery = $db->prepare(
                'SELECT version, approved_version, status
                 FROM catalog_import_batches
                 WHERE id = :id AND organization_id = :org FOR UPDATE'
            );
            $batchQuery->execute(['id' => $batchId, 'org' => $organizationId]);
            $batch = $batchQuery->fetch();
            if (!$batch || $batch['status'] !== 'approved'
                || (int) $batch['approved_version'] !== (int) $batch['version']) {
                throw new CodedInvalidArgumentException('import.error.approved_version_required', 'Only the exact approved batch version can be applied.');
            }

            $rowsQuery = $db->prepare(
                'SELECT id, source_row_number, normalized_data, mapped_category_id,
                        mapped_unit_id, mapped_supplier_id, supplier_resolution, resolved_active,
                        mapping_confirmed, applied_product_id
                 FROM catalog_import_rows
                 WHERE batch_id = :batch AND organization_id = :org
                 ORDER BY source_row_number ASC FOR UPDATE'
            );
            $rowsQuery->execute(['batch' => $batchId, 'org' => $organizationId]);
            $rows = $rowsQuery->fetchAll();
            if ($rows === []) {
                throw new CodedInvalidArgumentException('import.error.empty_batch', 'Import batch has no rows.');
            }

            $insert = $db->prepare(
                'INSERT INTO products
                 (id, organization_id, category_id, base_unit_id, sku, name, description,
                  barcode, is_active, created_at, updated_at)
                 VALUES (:id, :org, :category, :unit, :sku, :name, :description,
                         NULL, :active, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $mark = $db->prepare(
                'UPDATE catalog_import_rows SET applied_product_id = :product
                 WHERE id = :row AND organization_id = :org AND applied_product_id IS NULL'
            );
            $applied = 0;
            foreach ($rows as $row) {
                if ((int) $row['mapping_confirmed'] !== 1 || $row['mapped_unit_id'] === null
                    || $row['resolved_active'] === null || $row['applied_product_id'] !== null
                    || $row['supplier_resolution'] === 'unresolved') {
                    throw new CodedInvalidArgumentException('import.error.batch_rows_invalid', 'Batch contains unresolved or previously applied rows.');
                }
                $data = json_decode((string) $row['normalized_data'], true, 512, JSON_THROW_ON_ERROR);
                $sku = trim((string) ($data['ID artikla'] ?? ''));
                $name = trim((string) ($data['Naziv artikla (latinica)'] ?? ''));
                $description = trim((string) ($data['Napomena za proveru'] ?? ''));
                if ($sku === '' || $name === '') {
                    throw new CodedInvalidArgumentException('import.error.source_identity_missing', 'A source row is missing its required ID or product name.');
                }
                $duplicate = $db->prepare(
                    'SELECT id FROM products
                     WHERE organization_id = :org AND (sku = :sku OR name = :name)
                     LIMIT 1'
                );
                $duplicate->execute(['org' => $organizationId, 'sku' => $sku, 'name' => $name]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new CodedInvalidArgumentException('import.error.product_conflict', 'A product with this source ID or name now exists. The whole batch was rolled back; review and stage a corrected workbook.');
                }
                if ($row['mapped_category_id'] !== null) {
                    $categoryCheck = $db->prepare(
                        'SELECT id FROM product_categories
                         WHERE id = :id AND organization_id = :org AND is_active = 1'
                    );
                    $categoryCheck->execute(['id' => $row['mapped_category_id'], 'org' => $organizationId]);
                    if ($categoryCheck->fetchColumn() === false) {
                        throw new CodedInvalidArgumentException('import.error.category_changed', 'A mapped category is no longer active. The whole batch was rolled back.');
                    }
                }
                $unitCheck = $db->prepare('SELECT id FROM units_of_measure WHERE id = :id');
                $unitCheck->execute(['id' => $row['mapped_unit_id']]);
                if ($unitCheck->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('import.error.unit_changed', 'A mapped unit is no longer available. The whole batch was rolled back.');
                }
                if ($row['supplier_resolution'] === 'linked' && $row['mapped_supplier_id'] !== null) {
                    $supplierCheck = $db->prepare(
                        'SELECT id FROM suppliers WHERE id = :id AND organization_id = :org AND is_active = 1'
                    );
                    $supplierCheck->execute(['id' => $row['mapped_supplier_id'], 'org' => $organizationId]);
                    if ($supplierCheck->fetchColumn() === false) {
                        throw new CodedInvalidArgumentException('import.error.supplier_changed', 'A mapped supplier is no longer active. The whole batch was rolled back.');
                    }
                }
                $productId = self::uuid();
                $insert->execute([
                    'id' => $productId, 'org' => $organizationId,
                    'category' => $row['mapped_category_id'], 'unit' => $row['mapped_unit_id'],
                    'sku' => $sku, 'name' => $name,
                    'description' => $description !== '' ? $description : null,
                    'active' => (int) $row['resolved_active'],
                ]);
                $mark->execute(['product' => $productId, 'row' => $row['id'], 'org' => $organizationId]);
                if ($mark->rowCount() !== 1) {
                    throw new CodedRuntimeException('common.error.generic', 'Could not link applied product to its source row.');
                }
                AuditLogger::record(
                    $organizationId, $membershipId, 'catalog.product.imported',
                    'product', $productId, null,
                    ['sku' => $sku, 'name' => $name, 'category_id' => $row['mapped_category_id'],
                     'base_unit_id' => $row['mapped_unit_id'], 'source_row' => (int) $row['source_row_number'],
                     'source_supplier_id' => $row['mapped_supplier_id'],
                     'supplier_resolution' => $row['supplier_resolution']]
                );
                $applied++;
            }

            $db->prepare(
                'UPDATE catalog_import_batches
                 SET status = \'applied\', applied_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :org'
            )->execute(['id' => $batchId, 'org' => $organizationId]);
            AuditLogger::record(
                $organizationId, $membershipId, 'catalog.import.applied',
                'catalog_import_batch', $batchId, ['status' => 'approved'],
                ['status' => 'applied', 'products_created' => $applied,
                 'approved_version' => (int) $batch['approved_version']]
            );
            $db->commit();
            return $applied;
        } catch (Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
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
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized to import the catalog.');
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

