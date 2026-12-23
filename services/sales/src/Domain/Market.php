<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

/** Markets decide the payment methods (ADR-0010): SPI in the UEMOA, cards elsewhere; Europe also gets order e-mails. */
enum Market: string
{
    case UEMOA = 'uemoa';
    case EUROPE = 'europe';
    case REST_OF_WORLD = 'rest_of_world';

    private const UEMOA_COUNTRIES = ['BJ', 'BF', 'CI', 'GW', 'ML', 'NE', 'SN', 'TG'];
    private const EUROPE_COUNTRIES = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO', 'CH', 'GB', 'MC', 'AD', 'SM'];

    public static function forCountry(string $country): self
    {
        $country = strtoupper($country);
        if (in_array($country, self::UEMOA_COUNTRIES, true)) {
            return self::UEMOA;
        }

        return in_array($country, self::EUROPE_COUNTRIES, true) ? self::EUROPE : self::REST_OF_WORLD;
    }
}
