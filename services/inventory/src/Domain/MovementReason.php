<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

enum MovementReason: string
{
    case SUPPLY = 'supply';
    case SALE = 'sale';
    case RETURN = 'return'; // goods back from a customer (refund), or sent back to a provider (negative)
    case ADJUSTMENT = 'adjustment';
    case LOSS = 'loss';
    case TRANSFER = 'transfer';
    case COUNT = 'count';
    case OPENING = 'opening'; // stock on hand declared when the catalogue was imported

    /** The reasons a person may enter by hand. */
    public static function manual(string $value): self
    {
        $reason = self::tryFrom($value);

        return $reason === self::ADJUSTMENT || $reason === self::LOSS ? $reason : throw new InventoryError('manual movements are adjustments or losses', 'INVALID_REASON', 'reason');
    }
}
