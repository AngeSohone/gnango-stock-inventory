<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Error\DomainError;

/** A marketing rule was broken: `code()` says which one, `field` (when any) which input. */
final class MarketingError extends DomainError
{
    public function __construct(string $message, private readonly string $errorCode, private readonly ?string $field = null, private readonly int $httpStatus = 422)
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
        return $this->field === null ? [] : ['field' => $this->field];
    }

    public static function invalidAccount(string $message, ?string $field = null): self
    {
        return new self($message, 'INVALID_SOCIAL_ACCOUNT', $field);
    }

    public static function invalidPost(string $message, ?string $field = null): self
    {
        return new self($message, 'INVALID_POST', $field);
    }

    public static function pageNotConnected(string $message): self
    {
        return new self($message, 'PAGE_NOT_CONNECTED');
    }

    public static function loginRefused(string $message): self
    {
        return new self($message, 'SOCIAL_LOGIN_REFUSED');
    }
}
