<?php
declare(strict_types=1);

namespace Procura\Core;

use InvalidArgumentException;
use Procura\Requisitions\DuplicateDemandException;
use Throwable;

/**
 * Converts internal exceptions to safe, localized user messages.
 * Exception details are retained in server logs and never sent to the browser.
 */
final class ErrorPresenter
{
    private const MESSAGE_KEYS = [
        'Requisition unit must match the product base unit.' => 'requisition.error.base_unit_mismatch',
        'Base unit cannot be changed after the product has been used in a requisition or purchase order.' => 'products.error.base_unit_locked',
        'An active requisition already exists for this product and location.' => 'requisition.error.duplicate_demand',
    ];

    private const ALLOWED_CODES = [
        'common.error.generic',
        'common.error.validation',
        'common.error.forbidden',
        'common.error.not_found',
        'requisition.error.base_unit_mismatch',
        'products.error.base_unit_locked',
        'requisition.error.duplicate_demand',
    ];

    public static function code(Throwable $exception): string
    {
        error_log(sprintf(
            '[PROCURA] %s: %s',
            $exception::class,
            $exception->getMessage()
        ));

        $key = self::MESSAGE_KEYS[$exception->getMessage()] ?? null;
        if ($key !== null) {
            return $key;
        }
        if ($exception instanceof InvalidArgumentException) {
            return 'common.error.validation';
        }
        if ($exception instanceof DuplicateDemandException) {
            return 'requisition.error.duplicate_demand';
        }
        return 'common.error.generic';
    }

    public static function message(Throwable $exception): string
    {
        return self::messageForCode(self::code($exception));
    }

    public static function messageForCode(string $code): string
    {
        if (!in_array($code, self::ALLOWED_CODES, true)) {
            $code = 'common.error.generic';
        }
        return Translator::instance()->translate($code);
    }
}
