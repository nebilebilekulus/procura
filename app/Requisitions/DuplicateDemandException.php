<?php
declare(strict_types=1);

namespace Procura\Requisitions;

use RuntimeException;

final class DuplicateDemandException extends RuntimeException
{
    /** @param array<string,mixed> $existing */
    public function __construct(private readonly array $existing)
    {
        parent::__construct('An active requisition already exists for this product and location.');
    }

    /** @return array<string,mixed> */
    public function existingDemand(): array
    {
        return $this->existing;
    }
}
