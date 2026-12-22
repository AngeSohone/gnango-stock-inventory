<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\DomainError;

/** A webhook that is not genuine (bad signature) or is not configured: refused, never trusted. */
final class WebhookRejected extends DomainError
{
    public function code(): string
    {
        return 'INVALID_SIGNATURE';
    }

    public function status(): int
    {
        return 400;
    }
}
