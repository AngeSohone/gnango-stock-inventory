<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;

/** A street or district, the city and a landmark: many addresses have no number ("near the market, blue gate"). */
final readonly class DeliveryAddress
{
    public function __construct(public string $line, public string $city, public ?string $country = null, public ?string $landmark = null)
    {
    }

    public static function of(string $line, string $city, ?string $country = null, ?string $landmark = null): self
    {
        $line = trim($line);
        $city = trim($city);
        if (mb_strlen($line) < 3 || mb_strlen($line) > 200 || $city === '' || mb_strlen($city) > 120) {
            throw new InvalidValue('give the delivery address (3 to 200 characters) and the city', 'delivery');
        }
        $country = $country === null || trim($country) === '' ? null : strtoupper(trim($country));
        if ($country !== null && preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new InvalidValue('the country is a two-letter code', 'delivery.country');
        }
        $landmark = $landmark === null ? null : mb_substr(trim($landmark), 0, 200);

        return new self($line, $city, $country, $landmark === '' ? null : $landmark);
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return ['line' => $this->line, 'city' => $this->city, 'country' => $this->country, 'landmark' => $this->landmark];
    }
}
