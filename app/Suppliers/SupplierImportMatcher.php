<?php
declare(strict_types=1);

namespace Procura\\Suppliers;

/**
 * Deterministic, non-mutating matching rules for Octopus supplier imports.
 *
 * This class deliberately does not write to the database. A preview/apply
 * workflow must require explicit approval before any supplier is changed.
 */
final class SupplierImportMatcher
{
    /**
     * @param array<int, array<string, mixed>> $rows Octopus rows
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

        $preview = [];
        foreach ($rows as $index => $row) {
            $isSupplier = self::yes($row['Dobavljač'] ?? $row['Dobavljac'] ?? null);
            $pib = self::identifier($row['PIB'] ?? null);
            $registration = self::identifier($row['Matični broj'] ?? $row['Maticni broj'] ?? null);
            $name = trim((string) ($row['Naziv'] ?? ''));

            $item = [
                'row' => $index + 1,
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
            } elseif ($pib === '0') {
                $item['status'] = 'manual_review';
                $item['reason'] = 'PIB is zero; do not import as a regular legal supplier.';
            } elseif ($name === '') {
                $item['status'] = 'manual_review';
                $item['reason'] = 'Supplier name is missing.';
            } else {
                $matches = $pib !== null ? ($byPib[$pib] ?? []) : [];
                $method = 'pib';

                if ($matches === [] && $registration !== null) {
                    $matches = $byRegistration[$registration] ?? [];
                    $method = 'registration_number';
                }

                if (count($matches) === 1) {
                    $item['status'] = 'matched';
                    $item['match_method'] = $method;
                    $item['match_supplier_id'] = (string) $matches[0]['id'];
                } elseif (count($matches) > 1) {
                    $item['status'] = 'manual_review';
                    $item['reason'] = 'Legal identifier matches more than one existing supplier.';
                } else {
                    $nameMatches = $byName[self::nameKey($name)] ?? [];
                    if (count($nameMatches) === 1) {
                        $item['status'] = 'manual_review';
                        $item['match_method'] = 'exact_name_candidate';
                        $item['match_supplier_id'] = (string) $nameMatches[0]['id'];
                        $item['reason'] = 'Name-only match requires explicit human confirmation.';
                    } elseif (count($nameMatches) > 1) {
                        $item['status'] = 'manual_review';
                        $item['reason'] = 'Name matches multiple existing suppliers.';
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
            'č' => 'c', 'ć' => 'c', 'š' => 's', 'ž' => 'z', 'đ' => 'dj',
        ]);
        return preg_replace('/\\s+/u', ' ', $value) ?? '';
    }
}
