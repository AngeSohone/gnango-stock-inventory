<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;

enum PaymentMethod: string
{
    case SPI = 'spi';
    case STRIPE = 'stripe';
    case MOBILE_MONEY = 'mobile_money';
    case BANK_TRANSFER = 'bank_transfer';
    case CASH = 'cash';

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('method must be spi, stripe, mobile_money, bank_transfer or cash', 'method');
    }

    /** Paid through the platform's provider (the owner starts it, the provider confirms it). */
    public function online(): bool
    {
        return $this === self::SPI || $this === self::STRIPE;
    }
}
