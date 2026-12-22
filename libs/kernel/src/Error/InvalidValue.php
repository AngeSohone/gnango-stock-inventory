<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** A value breaks a business rule. */
final class InvalidValue extends DomainError
{
    public function code(): string
    {
        return 'INVALID_VALUE';
    }

    public function status(): int
    {
        return 422;
    }

    public function __construct(string $message, private readonly ?string $field = null)
    {
        parent::__construct($message);
    }

    public function details(): array
    {
        return $this->field === null ? [] : ['field' => $this->field];
    }
}
