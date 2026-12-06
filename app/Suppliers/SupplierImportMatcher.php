<?php
declare(strict_types=1);

namespace Procura\Suppliers;

/**
 * Deterministic, non-mutating matching rules for Octopus supplier imports.
 * Database writes must happen only after an explicit, versioned approval.
 */
final class SupplierImportMatcher
{
    /**
     * @param array<int, array<string, mixed>> $rows Octopus rows, in worksheet order
     * @param array<int, array<string, mixed>> $existing Existing tenant suppliers
     * @return array<int, array<string, mixed>>
     */
    public function preview(array $rows, array $existing): array
    {
        $byPib = [];
        $byRegistration = [];
        $byName = [];

        foreach ($existing as $supplier) {
            $pib = self::identifier($supplier['pib'] ?? null);
            $registration = self::identifier($supplier['registration_number'] ?? null);
            $name = self::nameKey((string) ($supplier['name'] ?? ''));

            if ($pib !== null) {
                $byPib[$pib][] = $supplier;
            }
            if ($registration !== null) {
                $byRegistration[$registration][] = $supplier;
            }
            if ($name !== '') {
                $byName[$name][] = $supplier;
            }
        }

        $sourceIdentifierCounts = ['pib' => [], 'registration_number' => []];
        foreach ($rows as $row) {
            if (!self::yes($row['Dobavljač'] ?? $row['Dobavljac'] ?? null)) {
                continue;
            }
            $pib = self::identifier($row['PIB'] ?? null);
            $registration = self::identifier($row['Matični broj'] ?? $row['Maticni broj'] ?? null);
            if ($pib !== null && trim($pib, '0') !== '') {
                $sourceIdentifierCounts['pib'][$pib] = ($sourceIdentifierCounts['pib'][$pib] ?? 0) + 1;
            }
            if ($registration !== null) {
                $sourceIdentifierCounts['registration_number'][$registration] =
                    ($sourceIdentifierCounts['registration_number'][$registration] ?? 0) + 1;
            }
        }

        $preview = [];
        foreach ($rows as $index => $row) {
            $isSupplier = self::yes($row['Dobavljač'] ?? $row['Dobavljac'] ?? null);
            $pib = self::identifier($row['PIB'] ?? null);
            $registration = self::identifier($row['Matični broj'] ?? $row['Maticni broj'] ?? null);
            $name = trim((string) ($row['Naziv'] ?? ''));
            $rowNumber = is_int($index) ? $index + 2 : count($preview) + 2;

            $item = [
                'row' => $rowNumber,
                'name' => $name,
                'eligible' => $isSupplier,
                'match_method' => null,
                'match_supplier_id' => null,
                'status' => 'new_candidate',
                'reason' => null,
            ];

            if (!$isSupplier) {
                $item['status'] = 'excluded';
                $item['reason'] = 'Row is not marked as a supplier in Octopus.';
            } elseif ($pib !== null && trim($pib, '0') === '') {
                $item['status'] = 'manual_review';
                $item['reason'] = 'PIB is zero; do not import as a regular legal supplier.';
            } elseif ($name === '') {
                $item['status'] = 'manual_review';
                $item['reason'] = 'Supplier name is missing.';
            } elseif (($pib !== null && strlen($pib) !== 9)
                || ($registration !== null && strlen($registration) !== 8)) {
                $item['status'] = 'manual_review';
                $item['reason'] = 'PIB must contain 9 digits and registration number must contain 8 digits.';
            } elseif (($pib !== null && ($sourceIdentifierCounts['pib'][$pib] ?? 0) > 1)
                || ($registration !== null && ($sourceIdentifierCounts['registration_number'][$registration] ?? 0) > 1)) {
                $item['status'] = 'manual_review';
                $item['reason'] = 'A legal identifier is duplicated in the uploaded workbook.';
            } else {
                $pibMatches = $pib !== null ? ($byPib[$pib] ?? []) : [];
                $registrationMatches = $registration !== null ? ($byRegistration[$registration] ?? []) : [];

                if (count($pibMatches) > 1 || count($registrationMatches) > 1) {
                    $item['status'] = 'manual_review';
                    $item['reason'] = 'Legal identifier matches more than one existing supplier.';
                } elseif ($pibMatches !== [] && $registrationMatches !== []
                    && (string) $pibMatches[0]['id'] !== (string) $registrationMatches[0]['id']) {
                    $item['status'] = 'manual_review';
                    $item['reason'] = 'PIB and registration number point to different existing suppliers.';
                } elseif ($pibMatches !== []) {
                    $item['status'] = 'matched';
                    $item['match_method'] = 'pib';
                    $item['match_supplier_id'] = (string) $pibMatches[0]['id'];
                } elseif ($registrationMatches !== []) {
                    $item['status'] = 'matched';
                    $item['match_method'] = 'registration_number';
                    $item['match_supplier_id'] = (string) $registrationMatches[0]['id'];
                } else {
                    $nameMatches = $byName[self::nameKey($name)] ?? [];
                    if (count($nameMatches) === 1) {
                        $item['status'] = 'manual_review';
                        $item['match_method'] = 'exact_name_candidate';
                        $item['match_supplier_id'] = (string) $nameMatches[0]['id'];
                        $item['reason'] = 'Name-only match requires explicit human confirmation.';
                    } elseif (count($nameMatches) > 1) {
                        $item['status'] = 'manual_review';
                        $item['reason'] = 'Name matches multiple suppliers.';
                    }
                }
            }

            $preview[] = $item;
        }

        return $preview;
    }

    private static function yes(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(mb_strtolower(trim((string) $value), 'UTF-8'), ['da', 'yes', '1', 'true'], true);
    }

    private static function identifier(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = preg_replace('/\\D+/', '', (string) $value);
        return $value === '' ? null : $value;
    }

    private static function nameKey(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = strtr($value, [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd',
            'ђ' => 'dj', 'е' => 'e', 'ж' => 'z', 'з' => 'z', 'и' => 'i',
            'ј' => 'j', 'к' => 'k', 'л' => 'l', 'љ' => 'lj', 'м' => 'm',
            'н' => 'n', 'њ' => 'nj', 'о' => 'o', 'п' => 'p', 'р' => 'r',
            'с' => 's', 'т' => 't', 'ћ' => 'c', 'у' => 'u', 'ф' => 'f',
            'х' => 'h', 'ц' => 'c', 'ч' => 'c', 'џ' => 'dz', 'ш' => 's',
            'č' => 'c', 'ć' => 'c', 'š' => 's', 'ž' => 'z', 'đ' => 'dj',
        ]);
        return preg_replace('/\\s+/u', ' ', $value) ?? '';
    }
}
