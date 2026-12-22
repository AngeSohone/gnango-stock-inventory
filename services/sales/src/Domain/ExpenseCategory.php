<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;

enum ExpenseCategory: string
{
    case RENT = 'rent';
    case SALARIES = 'salaries';
    case TRANSPORT = 'transport';
    case MARKETING = 'marketing';
    case UTILITIES = 'utilities'; // electricity, water, internet, phone
    case TAXES = 'taxes';
    case OTHER = 'other';

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('category must be one of: rent, salaries, transport, marketing, utilities, taxes, other', 'category');
    }
}
