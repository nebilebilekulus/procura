<?php
declare(strict_types=1);

namespace Procura\Core;

use InvalidArgumentException;
use Throwable;

/**
 * Validation exception carrying a stable, internal error code.
 *
 * The message is diagnostic only; ErrorPresenter resolves the user-facing
 * message from the active locale catalogue.
 */
final class CodedInvalidArgumentException extends InvalidArgumentException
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
