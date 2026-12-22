<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;

enum PaymentMethod: string
{
    case CASH = 'cash';
    case MOBILE_MONEY = 'mobile_money';
    case CARD = 'card';

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('payment method must be one of: cash, mobile_money, card', 'payment_method');
    }
}
