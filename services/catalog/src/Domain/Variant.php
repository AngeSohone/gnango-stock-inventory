<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

final readonly class Variant
{
    public function __construct(public string $id, public string $sku, public ?string $name, public Money $price)
    {
    }

    public static function create(string $sku, ?string $name, Money $price): self
    {
        $sku = strtoupper(trim($sku));
        if (preg_match('/^[A-Z0-9][A-Z0-9._-]{0,39}$/', $sku) !== 1) {
            throw new InvalidValue('a reference has 1 to 40 letters, digits, dots, dashes or underscores', 'sku');
        }

        return new self(Ids::new(), $sku, $name !== null && trim($name) !== '' ? trim($name) : null, $price);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'sku' => $this->sku, 'name' => $this->name, 'price' => $this->price->toArray()];
    }
}
