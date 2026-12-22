<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Error\InvalidValue;

enum Network: string
{
    case FACEBOOK = 'facebook';
    case INSTAGRAM = 'instagram';

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('networks can be: facebook, instagram', 'networks');
    }
}
