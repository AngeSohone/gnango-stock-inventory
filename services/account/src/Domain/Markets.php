<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Money\Currency;

/** The country decides the market, the currencies a shop may use, its starting VAT and how it is paid out. */
final class Markets
{
    /** The eight WAEMU members: XOF and BCEAO's instant payment system (SPI). */
    private const UEMOA = ['BJ', 'BF', 'CI', 'GW', 'ML', 'NE', 'SN', 'TG'];
    private const EUROPE = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO', 'CH', 'GB', 'MC', 'AD', 'SM'];
    private const OTHER = ['CM', 'GA', 'CG', 'CD', 'TD', 'CF', 'GQ', 'GN', 'GH', 'NG', 'GM', 'SL', 'LR', 'MR', 'CV', 'MA', 'TN', 'DZ', 'US', 'CA'];

    /** Standard VAT (%) a new shop starts with; a country without a single national rate starts at 0 (the owner sets it). */
    private const VAT = [
        'BJ' => '18', 'BF' => '18', 'CI' => '18', 'GW' => '19', 'ML' => '18', 'NE' => '19', 'SN' => '18', 'TG' => '18',
        'AT' => '20', 'BE' => '21', 'BG' => '20', 'HR' => '25', 'CY' => '19', 'CZ' => '21', 'DK' => '25', 'EE' => '24',
        'FI' => '25.5', 'FR' => '20', 'DE' => '19', 'GR' => '24', 'HU' => '27', 'IE' => '23', 'IT' => '22', 'LV' => '21',
        'LT' => '21', 'LU' => '17', 'MT' => '18', 'NL' => '21', 'PL' => '23', 'PT' => '23', 'RO' => '21', 'SK' => '23',
        'SI' => '22', 'ES' => '21', 'SE' => '25', 'IS' => '24', 'LI' => '8.1', 'NO' => '25', 'CH' => '8.1', 'GB' => '20',
        'MC' => '20', 'AD' => '4.5',
        'CM' => '19.25', 'GA' => '18', 'CG' => '18.9', 'CD' => '16', 'TD' => '18', 'GN' => '18', 'MA' => '20',
        'TN' => '19', 'DZ' => '19', 'NG' => '7.5', 'MR' => '16', 'CV' => '15', 'CA' => '5',
    ];

    /** @return list<string> */
    public static function uemoa(): array
    {
        return self::UEMOA;
    }

    /** @return list<string> every country a shop can be opened in, sorted */
    public static function supported(): array
    {
        $all = [...self::UEMOA, ...self::EUROPE, ...self::OTHER];
        sort($all);

        return $all;
    }

    public static function normalise(string $country): string
    {
        $code = strtoupper(trim($country));
        if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
            throw new InvalidValue('country must be an ISO 3166-1 alpha-2 code', 'country');
        }

        return $code;
    }

    public static function marketOf(string $country): Market
    {
        $code = self::normalise($country);

        return match (true) {
            in_array($code, self::UEMOA, true) => Market::UEMOA,
            in_array($code, self::EUROPE, true) => Market::EUROPE,
            default => Market::REST_OF_WORLD,
        };
    }

    /** @return list<Currency> the first one is the default */
    public static function currencies(Market $market): array
    {
        return match ($market) {
            Market::UEMOA => [Currency::XOF],
            Market::EUROPE => [Currency::EUR, Currency::USD],
            Market::REST_OF_WORLD => [Currency::USD, Currency::EUR],
        };
    }

    /** The standard VAT as basis points (18 % = 1800). */
    public static function defaultTaxBp(string $country): int
    {
        return (int) round((float) (self::VAT[self::normalise($country)] ?? '0') * 100);
    }

    /** @return array{code: string, market: string, currency: string, currencies: list<string>, tax_rate: string, payout_provider: string} */
    public static function profile(string $country): array
    {
        $code = self::normalise($country);
        $market = self::marketOf($code);
        $currencies = self::currencies($market);

        return [
            'code' => $code,
            'market' => $market->value,
            'currency' => $currencies[0]->value,
            'currencies' => array_map(static fn (Currency $c): string => $c->value, $currencies),
            'tax_rate' => Rates::format(self::defaultTaxBp($code)),
            'payout_provider' => $market === Market::UEMOA ? 'spi' : 'stripe',
        ];
    }
}
