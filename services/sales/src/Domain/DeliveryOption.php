<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;

enum DeliveryOption: string
{
    case STANDARD = 'standard';
    case EXPRESS = 'express'; // faster, charged its own fee

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('delivery option must be standard or express', 'delivery_option');
    }
}
