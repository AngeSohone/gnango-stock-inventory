<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

/** A payment or social-network API Gnango itself holds credentials for. */
enum Provider: string
{
    case STRIPE = 'stripe';
    case SPI = 'spi';
    case META = 'meta';
    case WHATSAPP = 'whatsapp';
    case TIKTOK_SHOP = 'tiktok_shop';

    public function kind(): string
    {
        return match ($this) {
            self::STRIPE, self::SPI => 'payment',
            default => 'social',
        };
    }

    /** @return list<string> markets served, informational for the console */
    public function markets(): array
    {
        return match ($this) {
            self::STRIPE => ['europe', 'rest_of_world'],
            self::SPI => ['uemoa'],
            default => ['uemoa', 'europe', 'rest_of_world'],
        };
    }
}
