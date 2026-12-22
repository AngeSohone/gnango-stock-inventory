<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

enum Unit: string
{
    case PIECE = 'piece';
    case KG = 'kg';
    case LITRE = 'l';
    case METRE = 'm';
    case PACK = 'pack';

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new CatalogError('unit is piece, kg, l, m or pack', 'INVALID_UNIT', 'unit');
    }
}
