<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;

enum PaymentMethod: string
{
    case SPI = 'spi'; // BCEAO instant payment (UEMOA), online
    case CARD = 'card'; // Stripe, online
    case CASH = 'cash'; // in the shop
    case MOBILE_MONEY = 'mobile_money'; // received directly by the shop (Wave, Orange Money...)
    case PAYPAL = 'paypal'; // the customer pays the owner's PayPal; the owner confirms when it arrived
    case BANK_TRANSFER = 'bank_transfer'; // the customer pays the owner's bank account; the owner confirms
    case PAYPAL_CHECKOUT = 'paypal_checkout'; // the owner connected PayPal: PayPal confirms by webhook

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('unknown payment method', 'payment_method');
    }

    /** Paid at the counter, recorded by the seller. */
    public function inShop(): bool
    {
        return $this === self::CASH || $this === self::MOBILE_MONEY;
    }

    /** The money goes straight to the owner: nothing confirms it but the owner. */
    public function manual(): bool
    {
        return $this === self::PAYPAL || $this === self::BANK_TRANSFER;
    }

    /** A provider confirms it (webhook). */
    public function online(): bool
    {
        return $this === self::SPI || $this === self::CARD || $this === self::PAYPAL_CHECKOUT;
    }
}
