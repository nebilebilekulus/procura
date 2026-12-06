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

    public static function message(Throwable $exception): string
    {
        error_log(sprintf(
            '[PROCURA] %s: %s',
            $exception::class,
            $exception->getMessage()
        ));

        $translator = Translator::instance();
        $key = self::MESSAGE_KEYS[$exception->getMessage()] ?? null;
        if ($key !== null) {
            return $translator->translate($key);
        }
        if ($exception instanceof InvalidArgumentException) {
            return $translator->translate('common.error.validation');
        }
        if ($exception instanceof DuplicateDemandException) {
            return $translator->translate('requisition.error.duplicate_demand');
        }
        return $translator->translate('common.error.generic');
    }
}
