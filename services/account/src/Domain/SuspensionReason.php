<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;

enum SuspensionReason: string
{
    case NON_PAYMENT = 'non_payment'; // lifted by the next payment
    case OTHER = 'other'; // fraud, abuse, the owner's request…: only an administrator lifts it

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('reason must be non_payment or other', 'reason');
    }
}
