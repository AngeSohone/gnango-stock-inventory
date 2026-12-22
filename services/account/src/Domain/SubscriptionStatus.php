<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;

enum SubscriptionStatus: string
{
    case TRIAL = 'trial';
    case ACTIVE = 'active';
    case EXPIRED = 'expired'; // the demo or the paid period ended: the shop is blocked until a payment
    case SUSPENDED = 'suspended'; // a platform admin suspended it

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('status must be trial, active, expired or suspended', 'status');
    }

    public function blocked(): bool
    {
        return $this === self::EXPIRED || $this === self::SUSPENDED;
    }
}
