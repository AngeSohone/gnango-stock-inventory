<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\DomainError;

/** A sales rule was broken: `code()` says which one, `details` carries what the client may need (the field, the state, the shortages). */
final class SalesError extends DomainError
{
    /** @param array<string, scalar|null> $details */
    public function __construct(string $message, private readonly string $errorCode, private readonly array $details = [], private readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return $this->httpStatus;
    }

    public function details(): array
    {
        return $this->details;
    }

    public static function field(string $message, string $code, string $field): self
    {
        return new self($message, $code, ['field' => $field]);
    }
}
