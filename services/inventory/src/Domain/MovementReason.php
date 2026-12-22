<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

enum MovementReason: string
{
    case SUPPLY = 'supply';
    case ADJUSTMENT = 'adjustment';
    case LOSS = 'loss';
    case OPENING = 'opening'; // stock on hand declared when the catalogue is set up
    case SALE = 'sale'; // an order was paid (from sales' event, never entered by hand)
    case RETURN = 'return'; // an order was refunded: the goods are back (from sales' event)

    /** The reasons a person may enter by hand (sales and returns will come from sales' events). */
    public static function manual(string $value): self
    {
        $reason = self::tryFrom($value);

        return $reason !== null && $reason !== self::SALE && $reason !== self::RETURN ? $reason : throw new \Gnango\Kernel\Error\InvalidValue('reason must be one of: supply, adjustment, loss, opening', 'reason');
    }
}
