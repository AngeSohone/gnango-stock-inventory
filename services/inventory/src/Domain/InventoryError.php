<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Error\DomainError;

/** A stock rule was broken: `code()` says which one, `field` (when any) which input. */
final class InventoryError extends DomainError
{
    public function __construct(string $message, private readonly string $errorCode, private readonly ?string $field = null)
    {
        parent::__construct($message);
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function details(): array
    {
        return $this->field === null ? [] : ['field' => $this->field];
    }
}
