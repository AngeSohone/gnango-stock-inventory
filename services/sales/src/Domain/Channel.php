<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;

/** Where the order came from. */
enum Channel: string
{
    case STORE = 'store'; // in the shop
    case FACEBOOK = 'facebook';
    case INSTAGRAM = 'instagram';
    case WHATSAPP = 'whatsapp';
    case TIKTOK = 'tiktok';
    case WEB = 'web'; // the payment link shared elsewhere (SMS, website...)
    case OTHER = 'other';

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('channel must be one of: store, facebook, instagram, whatsapp, tiktok, web, other', 'channel');
    }
}
