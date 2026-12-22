<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;

final class Shop extends AggregateRoot
{
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly Currency $currency,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    public static function create(string $name, string $currency, \DateTimeImmutable $now): self
    {
        $name = trim($name);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            throw new InvalidValue('the shop name has 2 to 120 characters', 'name');
        }
        $parsed = Currency::tryFrom($currency);
        if ($parsed === null) {
            throw new InvalidValue('currency must be XOF, EUR or USD', 'currency');
        }
        $shop = new self(Ids::new(), $name, $parsed, $now);
        $shop->record(new ShopCreated($shop->id, $shop->name, $parsed->value));

        return $shop;
    }

    /** Rebuilds a stored shop: no validation (it was valid when saved) and no event. */
    public static function restore(string $id, string $name, string $currency, \DateTimeImmutable $createdAt): self
    {
        return new self($id, $name, Currency::from($currency), $createdAt);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'currency' => $this->currency->value,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
        ];
    }
}
