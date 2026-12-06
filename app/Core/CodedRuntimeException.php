<?php
declare(strict_types=1);

namespace Procura\Core;

use RuntimeException;
use Throwable;

/**
 * Runtime exception carrying a stable, internal error code.
 *
 * The message is for diagnostics only. User-facing output must be resolved
 * through ErrorPresenter and the localized catalogue.
 */
final class CodedRuntimeException extends RuntimeException
{
    public function __construct(
        private readonly string $errorCode,
        string $message = '',
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
