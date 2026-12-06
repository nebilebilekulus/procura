<?php
declare(strict_types=1);

namespace Procura\Suppliers;

use InvalidArgumentException;
use Procura\Core\CodedInvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Database;
use RuntimeException;
use Procura\Core\CodedRuntimeException;
use Throwable;

/**
 * Versioned Octopus supplier registry import.
 * Upload and preview are read-only; live supplier rows change only after approval.
 */
final class SupplierImportService
{
    private const REQUIRED_HEADERS = [
        'pib' => 'PIB',
        'registration_number' => 'Matični broj',
        'jbkjs' => 'JBKJS',
        'name' => 'Naziv',
        'address' => 'Adresa',
        'phone' => 'Telefon',
        'email' => 'Email',
        'is_customer' => 'Kupac',
        'is_supplier' => 'Dobavljač',
        'vat_registered' => 'U sistemu PDV',
        'is_active' => 'Aktivan',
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
        if ((int) filesize($temporaryPath) > 10 * 1024 * 1024) {
            throw new CodedInvalidArgumentException('import.error.file_too_large', 'Workbook exceeds the 10 MB upload limit.');
        }

        $reader = IOFactory::createReaderForFile($temporaryPath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($temporaryPath);
        try {
            $sheet = $spreadsheet->getSheet(0);
            if ($sheet === null) {
                throw new CodedInvalidArgumentException('supplier_import.error.sheet_missing', 'Workbook does not contain a worksheet.');
            }

            $headerMap = [];
            foreach ($sheet->getRowIterator(1, 1) as $row) {
                foreach ($row->getCellIterator() as $cell) {
                    $key = self::headerKey((string) $cell->getFormattedValue());
                    if ($key !== '') {
                        $headerMap[$key] = $cell->getColumn();
                    }
                }
            }
            $resolvedHeaders = [];
            foreach (self::REQUIRED_HEADERS as $key => $label) {
                $normalizedHeader = self::headerKey($label);
                $column = $headerMap[$normalizedHeader] ?? null;
                if ($column === null && $key === 'vat_registered') {
                    $column = $headerMap['usistemupdva'] ?? $headerMap['usistemupdvau'] ?? null;
                }
                if ($column === null) {
                    throw new CodedInvalidArgumentException('supplier_import.error.required_column', 'Missing required supplier column: ' . $label);
                }
                $resolvedHeaders[$key] = $column;
            }

            $lastRow = $sheet->getHighestDataRow();
            if ($lastRow > 501) {
                throw new CodedInvalidArgumentException('supplier_import.error.rows_limit', 'Worksheet exceeds the 500-row import limit.');
            }

            $sourceRows = [];
            for ($rowNumber = 2; $rowNumber <= $lastRow; $rowNumber++) {
                $original = [];
                $normalized = [];
                foreach (self::REQUIRED_HEADERS as $key => $label) {
                    $value = trim((string) $sheet->getCell($resolvedHeaders[$key] . $rowNumber)->getFormattedValue());
                    $original[$label] = $value;
                    $normalized[$label] = $value;
                }
                if (count(array_filter($normalized, static fn (string $value): bool => $value !== '')) === 0) {
                    continue;
                }
                $sourceRows[] = [
                    'source_row_number' => $rowNumber,
                    'original_data' => $original,
                    'normalized_data' => $normalized,
                ];
            }
            if ($sourceRows === []) {
                throw new CodedInvalidArgumentException('supplier_import.error.no_data', 'Worksheet contains no supplier data rows.');
            }

            $sourceHash = hash_file('sha256', $temporaryPath);
            if ($sourceHash === false) {
                throw new CodedRuntimeException('common.error.generic', 'Could not calculate workbook checksum.');
            }

            $db = Database::connection();
            $existingQuery = $db->prepare(
                'SELECT id, name, pib, registration_number, is_active
                 FROM suppliers WHERE organization_id = :org'
            );
            $existingQuery->execute(['org' => $organizationId]);
            $existing = $existingQuery->fetchAll();

            $matcherRows = array_map(
                static fn (array $row): array => $row['normalized_data'],
                $sourceRows
            );
            $matches = (new SupplierImportMatcher())->preview($matcherRows, $existing);
            foreach ($matches as $index => &$match) {
                $match['row'] = $sourceRows[$index]['source_row_number'];
                if (!in_array(mb_strtolower(trim((string) ($sourceRows[$index]['normalized_data']['Dobavljač'] ?? '')), 'UTF-8'), ['da', 'yes', '1', 'true'], true)
                    && !in_array(mb_strtolower(trim((string) ($sourceRows[$index]['normalized_data']['Dobavljač'] ?? '')), 'UTF-8'), ['ne', 'no', '0', 'false'], true)) {
                    $match['status'] = 'manual_review';
                    $match['reason'] = 'Supplier flag is missing or unrecognized.';
                    $match['match_supplier_id'] = null;
                    $match['match_method'] = null;
                }
                if ($match['status'] === 'matched') {
                    foreach ($existing as $supplier) {
                        if ((string) $supplier['id'] === (string) $match['match_supplier_id']
                            && (int) $supplier['is_active'] !== 1) {
                            $match['status'] = 'manual_review';
                            $match['reason'] = 'Matched supplier is inactive; confirm whether it should be reactivated.';
                            break;
                        }
                    }
                }
            }
            unset($match);

            $batchId = self::uuid();
            $db->beginTransaction();
            try {
                $insertBatch = $db->prepare(
                    'INSERT INTO supplier_import_batches
                     (id, organization_id, uploaded_by_membership_id, source_filename, source_sha256,
                      source_sheet, status, version, total_rows, created_at)
                     VALUES (:id, :org, :member, :filename, :sha256, :sheet, \'validated\', 1, :total, UTC_TIMESTAMP())'
                );
                $insertBatch->execute([
                    'id' => $batchId,
                    'org' => $organizationId,
                    'member' => $membershipId,
                    'filename' => self::safeFilename($originalFilename),
                    'sha256' => $sourceHash,
                    'sheet' => self::safeFilename((string) $sheet->getTitle()),
                    'total' => count($sourceRows),
                ]);

                $insertRow = $db->prepare(
                    'INSERT INTO supplier_import_rows
                     (id, organization_id, batch_id, source_sheet, source_row_number,
                      original_data, normalized_data, match_status, match_method,
                      matched_supplier_id, match_reason, resolution, created_at)
                     VALUES (:id, :org, :batch, :sheet, :row, :original, :normalized,
                             :match_status, :match_method, :matched_supplier_id, :match_reason, :resolution, UTC_TIMESTAMP())'
                );
                $counts = ['matched' => 0, 'new_candidate' => 0, 'manual_review' => 0, 'excluded' => 0];
                foreach ($sourceRows as $index => $source) {
                    $match = $matches[$index];
                    $counts[$match['status']] = ($counts[$match['status']] ?? 0) + 1;
                    $resolution = match ($match['status']) {
                        'matched' => 'update_existing',
                        'new_candidate' => 'create_new',
                        'excluded' => 'exclude',
                        default => 'pending',
                    };
                    $insertRow->execute([
                        'id' => self::uuid(),
                        'org' => $organizationId,
                        'batch' => $batchId,
                        'sheet' => (string) $sheet->getTitle(),
                        'row' => $source['source_row_number'],
                        'original' => json_encode($source['original_data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'normalized' => json_encode($source['normalized_data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'match_status' => $match['status'],
                        'match_method' => $match['match_method'],
                        'matched_supplier_id' => $match['match_supplier_id'],
                        'match_reason' => $match['reason'],
                        'resolution' => $resolution,
                    ]);
                }

                $db->prepare(
                    'UPDATE supplier_import_batches
                     SET matched_rows = :matched, new_rows = :new_rows,
                         manual_review_rows = :manual, excluded_rows = :excluded
                     WHERE id = :id AND organization_id = :org'
                )->execute([
                    'matched' => $counts['matched'],
                    'new_rows' => $counts['new_candidate'],
                    'manual' => $counts['manual_review'],
                    'excluded' => $counts['excluded'],
                    'id' => $batchId,
                    'org' => $organizationId,
                ]);

                AuditLogger::record(
                    $organizationId, $membershipId, 'supplier.import.staged',
                    'supplier_import_batch', $batchId, null,
                    ['filename' => self::safeFilename($originalFilename), 'sha256' => $sourceHash,
                     'total' => count($sourceRows), 'matched' => $counts['matched'],
                     'new' => $counts['new_candidate'], 'manual_review' => $counts['manual_review'],
                     'excluded' => $counts['excluded']]
                );
                $db->commit();
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $exception;
            }

            return $batchId;
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    public function listBatches(string $membershipId, string $organizationId): array
    {
        $this->authorize($membershipId, $organizationId);
        $query = Database::connection()->prepare(
            'SELECT id, source_filename, source_sheet, status, version, total_rows,
                    matched_rows, new_rows, manual_review_rows, excluded_rows, created_at
             FROM supplier_import_batches WHERE organization_id = :org
             ORDER BY created_at DESC LIMIT 50'
        );
        $query->execute(['org' => $organizationId]);
        return $query->fetchAll();
    }

    public function getBatch(string $membershipId, string $organizationId, string $batchId): array
    {
        $this->authorize($membershipId, $organizationId);
        $db = Database::connection();
        $batch = $db->prepare(
            'SELECT id, source_filename, source_sheet, source_sha256, status, version,
                    total_rows, matched_rows, new_rows, manual_review_rows, excluded_rows,
                    approved_version, created_at, approved_at, applied_at
             FROM supplier_import_batches WHERE id = :id AND organization_id = :org'
        );
        $batch->execute(['id' => $batchId, 'org' => $organizationId]);
        $result = $batch->fetch();
        if (!$result) {
            throw new CodedInvalidArgumentException('supplier_import.error.batch_not_found', 'Supplier import batch not found.');
        }

        $rows = $db->prepare(
            'SELECT source_row_number, original_data, normalized_data, match_status,
                    match_method, matched_supplier_id, match_reason, resolution, applied_supplier_id
             FROM supplier_import_rows
             WHERE batch_id = :batch AND organization_id = :org
             ORDER BY source_row_number ASC LIMIT 500'
        );
        $rows->execute(['batch' => $batchId, 'org' => $organizationId]);
        $result['rows'] = $rows->fetchAll();
        return $result;
    }

    public function resolveRow(
        string $membershipId,
        string $organizationId,
        string $batchId,
        int $sourceRowNumber,
        string $resolution,
        ?string $supplierId = null
    ): void {
        $this->authorize($membershipId, $organizationId);
        if (!in_array($resolution, ['create_new', 'update_existing', 'exclude'], true)) {
            throw new CodedInvalidArgumentException('supplier_import.error.decision_invalid', 'Unsupported supplier import decision.');
        }
        if (($resolution === 'update_existing') !== ($supplierId !== null)) {
            throw new CodedInvalidArgumentException('supplier_import.error.link_existing_only', 'Select an existing supplier only when linking this row to it.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $batch = $db->prepare(
                'SELECT status FROM supplier_import_batches
                 WHERE id = :id AND organization_id = :org FOR UPDATE'
            );
            $batch->execute(['id' => $batchId, 'org' => $organizationId]);
            $status = $batch->fetchColumn();
            if ($status === false || in_array($status, ['applied', 'cancelled'], true)) {
                throw new CodedInvalidArgumentException('supplier_import.error.batch_not_editable', 'Supplier import batch is not editable.');
            }

            $rowQuery = $db->prepare(
                'SELECT id, match_status, normalized_data
                 FROM supplier_import_rows
                 WHERE batch_id = :batch AND organization_id = :org
                   AND source_row_number = :row FOR UPDATE'
            );
            $rowQuery->execute(['batch' => $batchId, 'org' => $organizationId, 'row' => $sourceRowNumber]);
            $row = $rowQuery->fetch();
            if (!$row) {
                throw new CodedInvalidArgumentException('supplier_import.error.row_not_found', 'Supplier import row not found.');
            }
            if ($row['match_status'] === 'excluded' && $resolution !== 'exclude') {
                throw new CodedInvalidArgumentException('supplier_import.error.row_not_supplier', 'Rows not marked as suppliers cannot be imported.');
            }

            $data = json_decode((string) $row['normalized_data'], true, 512, JSON_THROW_ON_ERROR);
            if ($resolution !== 'exclude') {
                $pib = self::nullableDigits($data['PIB'] ?? null);
                $registration = self::nullableDigits($data['Matični broj'] ?? null);
                $zeroPib = $pib !== null && trim($pib, '0') === '';
                $invalidPib = $pib !== null && !$zeroPib && strlen($pib) !== 9;
                $invalidRegistration = $registration !== null && strlen($registration) !== 8;
                if ($resolution === 'create_new' && ($zeroPib || $invalidPib || $invalidRegistration)) {
                    throw new CodedInvalidArgumentException('supplier_import.error.identifiers_required', 'A new supplier requires a valid 9-digit PIB and 8-digit registration number, or blank identifiers.');
                }
                if ($resolution === 'update_existing' && ($zeroPib || $invalidPib)) {
                    $pib = null;
                }
                if ($resolution === 'update_existing' && $invalidRegistration) {
                    $registration = null;
                }
                if (trim((string) ($data['Naziv'] ?? '')) === '') {
                    throw new CodedInvalidArgumentException('supplier_import.error.name_required', 'A supplier name is required.');
                }

                $batchRows = $db->prepare(
                    'SELECT id, normalized_data FROM supplier_import_rows
                     WHERE batch_id = :batch AND organization_id = :org AND id <> :row'
                );
                $batchRows->execute(['batch' => $batchId, 'org' => $organizationId, 'row' => $row['id']]);
                foreach ($batchRows->fetchAll() as $otherRow) {
                    $otherData = json_decode((string) $otherRow['normalized_data'], true, 512, JSON_THROW_ON_ERROR);
                    $otherPib = self::nullableDigits($otherData['PIB'] ?? null);
                    $otherRegistration = self::nullableDigits($otherData['Matični broj'] ?? null);
                    if (($pib !== null && trim($pib, '0') !== '' && $pib === $otherPib)
                        || ($registration !== null && strlen($registration) === 8 && $registration === $otherRegistration)) {
                        throw new CodedInvalidArgumentException('supplier_import.error.duplicate_identifier', 'This legal identifier appears more than once in the workbook. Exclude the duplicate row or correct the source file.');
                    }
                }

                if ($pib !== null || $registration !== null) {
                    $duplicates = $db->prepare(
                        'SELECT id FROM suppliers
                         WHERE organization_id = :org
                           AND ((:pib_check IS NOT NULL AND pib = :pib_value)
                             OR (:registration_check IS NOT NULL AND registration_number = :registration_value))
                         LIMIT 10'
                    );
                    $duplicates->execute([
                        'org' => $organizationId,
                        'pib_check' => $pib, 'pib_value' => $pib,
                        'registration_check' => $registration, 'registration_value' => $registration,
                    ]);
                    foreach ($duplicates->fetchAll(\PDO::FETCH_COLUMN) as $duplicateId) {
                        if ($resolution === 'create_new' || (string) $duplicateId !== (string) $supplierId) {
                            throw new CodedInvalidArgumentException('supplier_import.error.identifier_in_use', 'A PIB or registration number is already assigned to another supplier. Correct the source or choose the existing record.');
                        }
                    }
                }
            }
            if ($resolution === 'create_new' && trim((string) ($data['Naziv'] ?? '')) === '') {
                throw new CodedInvalidArgumentException('supplier_import.error.name_required', 'A supplier name is required.');
            }
            if ($resolution === 'update_existing') {
                $supplier = $db->prepare(
                    'SELECT id FROM suppliers
                     WHERE id = :id AND organization_id = :org'
                );
                $supplier->execute(['id' => $supplierId, 'org' => $organizationId]);
                if ($supplier->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('supplier_import.error.supplier_not_found', 'Selected supplier was not found in this organization.');
                }
            }

            $db->prepare(
                'UPDATE supplier_import_rows SET resolution = :resolution,
                 matched_supplier_id = :supplier
                 WHERE id = :id AND organization_id = :org'
            )->execute([
                'resolution' => $resolution,
                'supplier' => $supplierId,
                'id' => $row['id'],
                'org' => $organizationId,
            ]);
            $pendingQuery = $db->prepare(
                'SELECT COUNT(*) FROM supplier_import_rows
                 WHERE batch_id = :batch AND organization_id = :org AND resolution = \'pending\''
            );
            $pendingQuery->execute(['batch' => $batchId, 'org' => $organizationId]);
            $pendingCount = (int) $pendingQuery->fetchColumn();
            $db->prepare(
                'UPDATE supplier_import_batches SET version = version + 1,
                 manual_review_rows = :pending, status = \'validated\',
                 approved_version = NULL, approved_at = NULL
                 WHERE id = :id AND organization_id = :org'
            )->execute(['pending' => $pendingCount, 'id' => $batchId, 'org' => $organizationId]);
            AuditLogger::record(
                $organizationId, $membershipId, 'supplier.import.row_resolved',
                'supplier_import_batch', $batchId, null,
                ['row' => $sourceRowNumber, 'resolution' => $resolution, 'supplier_id' => $supplierId]
            );
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function approveBatch(
        string $membershipId,
        string $organizationId,
        string $batchId,
        int $version
    ): void {
        $this->authorize($membershipId, $organizationId);
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $batch = $db->prepare(
                'SELECT version, status FROM supplier_import_batches
                 WHERE id = :id AND organization_id = :org FOR UPDATE'
            );
            $batch->execute(['id' => $batchId, 'org' => $organizationId]);
            $record = $batch->fetch();
            if (!$record || (int) $record['version'] !== $version || $record['status'] !== 'validated') {
                throw new CodedInvalidArgumentException('import.error.batch_changed', 'Batch changed or is not ready for approval. Reload the preview.');
            }
            $pending = $db->prepare(
                'SELECT COUNT(*) FROM supplier_import_rows
                 WHERE batch_id = :batch AND organization_id = :org AND resolution = \'pending\''
            );
            $pending->execute(['batch' => $batchId, 'org' => $organizationId]);
            if ((int) $pending->fetchColumn() !== 0) {
                throw new CodedInvalidArgumentException('supplier_import.error.manual_review_pending', 'Resolve every manual-review row before approval.');
            }
            $db->prepare(
                'UPDATE supplier_import_batches
                 SET status = \'approved\', approved_at = UTC_TIMESTAMP(), approved_version = version
                 WHERE id = :id AND organization_id = :org'
            )->execute(['id' => $batchId, 'org' => $organizationId]);
            AuditLogger::record(
                $organizationId, $membershipId, 'supplier.import.approved',
                'supplier_import_batch', $batchId, ['version' => $version],
                ['version' => $version, 'status' => 'approved']
            );
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function applyBatch(string $membershipId, string $organizationId, string $batchId): int
    {
        $this->authorize($membershipId, $organizationId);
        $db = Database::connection();
        $lockName = 'procura_supplier_import_' . substr(hash('sha256', $organizationId), 0, 32);
        $lockQuery = $db->prepare('SELECT GET_LOCK(:name, 10)');
        $lockQuery->execute(['name' => $lockName]);
        if ((int) $lockQuery->fetchColumn() !== 1) {
            throw new CodedRuntimeException('common.error.generic', 'Could not obtain the supplier import lock. Try again.');
        }
        try {
            $db->beginTransaction();
            $batchQuery = $db->prepare(
                'SELECT version, approved_version, status
                 FROM supplier_import_batches
                 WHERE id = :id AND organization_id = :org FOR UPDATE'
            );
            $batchQuery->execute(['id' => $batchId, 'org' => $organizationId]);
            $batch = $batchQuery->fetch();
            if (!$batch || $batch['status'] !== 'approved'
                || (int) $batch['approved_version'] !== (int) $batch['version']) {
                throw new CodedInvalidArgumentException('supplier_import.error.approved_version_required', 'Only the exact approved supplier batch version can be applied.');
            }

            $rowsQuery = $db->prepare(
                'SELECT id, source_row_number, normalized_data, match_status,
                        matched_supplier_id, resolution, applied_supplier_id
                 FROM supplier_import_rows
                 WHERE batch_id = :batch AND organization_id = :org
                 ORDER BY source_row_number ASC FOR UPDATE'
            );
            $rowsQuery->execute(['batch' => $batchId, 'org' => $organizationId]);
            $rows = $rowsQuery->fetchAll();
            if ($rows === []) {
                throw new CodedInvalidArgumentException('supplier_import.error.empty_batch', 'Supplier import batch has no rows.');
            }

            $insert = $db->prepare(
                'INSERT INTO suppliers
                 (id, organization_id, code, pib, registration_number, jbkjs, vat_registered,
                  is_customer, is_supplier, name, contact_name, email, phone, address,
                  payment_terms, currency, notes, is_active, created_at, updated_at)
                 VALUES
                 (:id, :org, NULL, :pib, :registration, :jbkjs, :vat,
                  :customer, 1, :name, NULL, :email, :phone, :address,
                  NULL, \'RSD\', NULL, :active, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $update = $db->prepare(
                'UPDATE suppliers SET
                    pib = COALESCE(:pib, pib),
                    registration_number = COALESCE(:registration, registration_number),
                    jbkjs = COALESCE(:jbkjs, jbkjs),
                    vat_registered = COALESCE(:vat, vat_registered),
                    is_customer = COALESCE(:customer, is_customer),
                    is_supplier = 1,
                    name = :name,
                    email = COALESCE(:email, email),
                    phone = COALESCE(:phone, phone),
                    address = COALESCE(:address, address),
                    is_active = :active,
                    updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :org'
            );

            $applied = 0;
            foreach ($rows as $row) {
                if ($row['resolution'] === 'pending' || $row['applied_supplier_id'] !== null) {
                    throw new CodedInvalidArgumentException('import.error.batch_rows_invalid', 'Batch contains unresolved or previously applied rows.');
                }
                if ($row['resolution'] === 'exclude') {
                    continue;
                }
                $data = json_decode((string) $row['normalized_data'], true, 512, JSON_THROW_ON_ERROR);
                $name = trim((string) ($data['Naziv'] ?? ''));
                $pib = self::nullableDigits($data['PIB'] ?? null);
                $registration = self::nullableDigits($data['Matični broj'] ?? null);
                $jbkjs = self::nullableDigits($data['JBKJS'] ?? null);
                $email = self::nullableTrim($data['Email'] ?? null);
                $phone = self::nullableTrim($data['Telefon'] ?? null);
                $address = self::nullableTrim($data['Adresa'] ?? null);
                $customer = self::flag($data['Kupac'] ?? null);
                $vat = self::flag($data['U sistemu PDV'] ?? null);
                $active = self::flag($data['Aktivan'] ?? null);
                if ($name === '' || $active === null
                    || (function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name)) > 190
                    || ($email !== null && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190))
                    || ($phone !== null && mb_strlen($phone, 'UTF-8') > 80)
                    || ($address !== null && mb_strlen($address, 'UTF-8') > 255)
                    || ($jbkjs !== null && strlen($jbkjs) > 20)) {
                    throw new CodedInvalidArgumentException('supplier_import.error.required_values', 'A row has missing or unrecognized required values. Correct the workbook and upload it again.');
                }
                if ($pib !== null && trim($pib, '0') === '') {
                    if ($row['resolution'] === 'create_new') {
                        throw new CodedInvalidArgumentException('supplier_import.error.zero_pib', 'PIB 0 is not accepted for regular supplier import.');
                    }
                    $pib = null;
                }
                if ($pib !== null && strlen($pib) !== 9) {
                    if ($row['resolution'] === 'create_new') {
                        throw new CodedInvalidArgumentException('supplier_import.error.pib_required', 'A new supplier requires a valid 9-digit PIB.');
                    }
                    $pib = null;
                }
                if ($registration !== null && strlen($registration) !== 8) {
                    if ($row['resolution'] === 'create_new') {
                        throw new CodedInvalidArgumentException('supplier_import.error.registration_required', 'A new supplier requires a valid 8-digit registration number.');
                    }
                    $registration = null;
                }

                if ($row['resolution'] === 'create_new') {
                    if ($pib !== null || $registration !== null) {
                        $duplicate = $db->prepare(
                            'SELECT id FROM suppliers
                             WHERE organization_id = :org
                               AND ((:pib_check IS NOT NULL AND pib = :pib_value)
                                 OR (:registration_check IS NOT NULL AND registration_number = :registration_value))
                             LIMIT 1 FOR UPDATE'
                        );
                        $duplicate->execute([
                            'org' => $organizationId,
                            'pib_check' => $pib, 'pib_value' => $pib,
                            'registration_check' => $registration, 'registration_value' => $registration,
                        ]);
                        if ($duplicate->fetchColumn() !== false) {
                            throw new CodedInvalidArgumentException('supplier_import.error.identifier_conflict', 'A supplier with this PIB or registration number now exists. Review the batch again; no rows were applied.');
                        }
                    }
                    $supplierId = self::uuid();
                    $insert->execute([
                        'id' => $supplierId, 'org' => $organizationId, 'pib' => $pib,
                        'registration' => $registration, 'jbkjs' => $jbkjs, 'vat' => $vat,
                        'customer' => $customer ?? 0, 'name' => $name, 'email' => $email,
                        'phone' => $phone, 'address' => $address, 'active' => $active,
                    ]);
                    AuditLogger::record(
                        $organizationId, $membershipId, 'supplier.created_from_import',
                        'supplier', $supplierId, null,
                        ['name' => $name, 'pib' => $pib, 'registration_number' => $registration,
                         'jbkjs' => $jbkjs, 'is_customer' => $customer, 'is_supplier' => 1,
                         'vat_registered' => $vat, 'is_active' => $active]
                    );
                } elseif ($row['resolution'] === 'update_existing') {
                    if (($pib !== null && strlen($pib) !== 9) || ($registration !== null && strlen($registration) !== 8)) {
                        throw new CodedInvalidArgumentException('supplier_import.error.identifier_length', 'A legal identifier has an invalid length. Correct the workbook before applying.');
                    }
                    $supplierId = (string) ($row['matched_supplier_id'] ?? '');
                    if ($supplierId === '') {
                        throw new CodedInvalidArgumentException('supplier_import.error.target_missing', 'An update decision is missing its target supplier.');
                    }
                    $beforeQuery = $db->prepare(
                        'SELECT id, pib, registration_number, jbkjs, vat_registered, is_customer,
                                is_supplier, name, email, phone, address, is_active
                         FROM suppliers WHERE id = :id AND organization_id = :org FOR UPDATE'
                    );
                    $beforeQuery->execute(['id' => $supplierId, 'org' => $organizationId]);
                    $before = $beforeQuery->fetch();
                    if (!$before) {
                        throw new CodedInvalidArgumentException('supplier_import.error.target_not_found', 'Target supplier no longer exists in this organization. Reload and review the batch.');
                    }
                    if ($pib !== null || $registration !== null) {
                        $duplicate = $db->prepare(
                            'SELECT id FROM suppliers
                             WHERE organization_id = :org AND id <> :target
                               AND ((:pib_check IS NOT NULL AND pib = :pib_value)
                                 OR (:registration_check IS NOT NULL AND registration_number = :registration_value))
                             LIMIT 1 FOR UPDATE'
                        );
                        $duplicate->execute([
                            'org' => $organizationId, 'target' => $supplierId,
                            'pib_check' => $pib, 'pib_value' => $pib,
                            'registration_check' => $registration, 'registration_value' => $registration,
                        ]);
                        if ($duplicate->fetchColumn() !== false) {
                            throw new CodedInvalidArgumentException('supplier_import.error.identifier_reassigned', 'A legal identifier is now assigned to another supplier. Review the batch again; no rows were applied.');
                        }
                    }
                    $update->execute([
                        'pib' => $pib, 'registration' => $registration, 'jbkjs' => $jbkjs,
                        'vat' => $vat, 'customer' => $customer, 'name' => $name,
                        'email' => $email, 'phone' => $phone, 'address' => $address,
                        'active' => $active, 'id' => $supplierId, 'org' => $organizationId,
                    ]);
                    if ($active === 0) {
                        $db->prepare(
                            'UPDATE product_suppliers
                             SET is_active = 0, is_preferred = 0, updated_at = UTC_TIMESTAMP()
                             WHERE supplier_id = :supplier AND organization_id = :org'
                        )->execute(['supplier' => $supplierId, 'org' => $organizationId]);
                    }
                    AuditLogger::record(
                        $organizationId, $membershipId, 'supplier.updated_from_import',
                        'supplier', $supplierId, $before,
                        ['name' => $name, 'pib' => $pib, 'registration_number' => $registration,
                         'jbkjs' => $jbkjs, 'is_customer' => $customer, 'is_supplier' => 1,
                         'vat_registered' => $vat, 'email' => $email, 'phone' => $phone,
                         'address' => $address, 'is_active' => $active]
                    );
                } else {
                    throw new CodedInvalidArgumentException('common.error.validation', 'Unsupported supplier import resolution.');
                }

                $db->prepare(
                    'UPDATE supplier_import_rows SET applied_supplier_id = :supplier
                     WHERE id = :id AND organization_id = :org AND applied_supplier_id IS NULL'
                )->execute(['supplier' => $supplierId, 'id' => $row['id'], 'org' => $organizationId]);
                $applied++;
            }

            $db->prepare(
                'UPDATE supplier_import_batches
                 SET status = \'applied\', applied_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :org'
            )->execute(['id' => $batchId, 'org' => $organizationId]);
            AuditLogger::record(
                $organizationId, $membershipId, 'supplier.import.applied',
                'supplier_import_batch', $batchId, ['status' => 'approved'],
                ['status' => 'applied', 'suppliers_changed' => $applied]
            );
            $db->commit();
            return $applied;
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        } finally {
            $releaseLock = $db->prepare('SELECT RELEASE_LOCK(:name)');
            $releaseLock->execute(['name' => $lockName]);
        }
    }

    private function authorize(string $membershipId, string $organizationId): void
    {
        if (!Authorization::allows($membershipId, $organizationId, 'supplier.manage')) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized to import suppliers.');
        }
    }

    private static function headerKey(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = strtr($value, [
            'č' => 'c', 'ć' => 'c', 'š' => 's', 'ž' => 'z', 'đ' => 'dj',
        ]);
        return preg_replace('/[^a-z0-9]+/u', '', $value) ?? '';
    }

    private static function digits(mixed $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    private static function nullableDigits(mixed $value): ?string
    {
        $digits = self::digits($value);
        return $digits === '' ? null : $digits;
    }

    private static function flag(mixed $value): ?int
    {
        $value = mb_strtolower(trim((string) $value), 'UTF-8');
        if (in_array($value, ['da', 'yes', '1', 'true', 'aktivno'], true)) {
            return 1;
        }
        if (in_array($value, ['ne', 'no', '0', 'false', 'neaktivno'], true)) {
            return 0;
        }
        return null;
    }

    private static function nullableTrim(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private static function safeFilename(string $filename): string
    {
        $name = basename($filename);
        return mb_substr($name, 0, 255, 'UTF-8');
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
