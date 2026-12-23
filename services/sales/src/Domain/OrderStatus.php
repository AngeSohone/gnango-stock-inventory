<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

enum OrderStatus: string
{
    case PLACED = 'placed'; // online: waiting for inventory to hold the units
    case AWAITING_PAYMENT = 'awaiting_payment'; // units held until expires_at
    case PAID = 'paid'; // a sale with its receipt
    case OUT_OF_STOCK = 'out_of_stock'; // inventory refused: nothing held, nothing to pay
    case CANCELLED = 'cancelled';
    case EXPIRED = 'expired'; // not paid in time

    /** The orders that still hold their units and may be paid or closed. */
    public function open(): bool
    {
        return $this === self::PLACED || $this === self::AWAITING_PAYMENT;
    }
}
