<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Error\DomainError;

final class ChannelNotLinked extends DomainError
{
    public function code(): string
    {
        return 'CHANNEL_NOT_LINKED';
    }

    public function status(): int
    {
        return 409;
    }
}
