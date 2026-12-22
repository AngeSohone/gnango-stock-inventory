<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** A service we call (a payment provider, the identity server) is unreachable, refused, or not configured. */
final class UpstreamError extends DomainError
{
    public function __construct(string $message, private readonly string $errorCode = 'UPSTREAM_ERROR', private readonly int $httpStatus = 502)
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
}
