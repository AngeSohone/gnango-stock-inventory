<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

final class Product extends AggregateRoot
{
    /** @param list<Variant> $variants */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $name,
        public readonly array $variants,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    /** @param list<Variant> $variants */
    public static function create(string $shopId, string $name, array $variants, \DateTimeImmutable $now): self
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 200) {
            throw new InvalidValue('the product name has 1 to 200 characters', 'name');
        }
        if ($variants === []) {
            throw new InvalidValue('a product needs at least one variant', 'variants');
        }
        $skus = array_map(static fn (Variant $v): string => $v->sku, $variants);
        if (count($skus) !== count(array_unique($skus))) {
            throw new InvalidValue('two variants share the same reference', 'variants');
        }
        $product = new self(Ids::new(), $shopId, $name, $variants, $now);
        $product->record(new ProductCreated(
            $product->id,
            $shopId,
            $name,
            $skus,
            array_map(static fn (Variant $v): array => ['id' => $v->id, 'sku' => $v->sku, 'name' => $v->name, 'price' => $v->price->toArray()], $variants),
        ));

        return $product;
    }

    /**
     * Rebuilds a stored product: no validation (it was valid when saved) and no event.
     *
     * @param list<Variant> $variants
     */
    public static function restore(string $id, string $shopId, string $name, array $variants, \DateTimeImmutable $createdAt): self
    {
        return new self($id, $shopId, $name, $variants, $createdAt);
    }

    /** @return list<string> */
    public function skus(): array
    {
        return array_map(static fn (Variant $v): string => $v->sku, $this->variants);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'variants' => array_map(static fn (Variant $v): array => $v->toArray(), $this->variants),
            'created_at' => $this->createdAt->format(\DATE_ATOM),
        ];
    }
}
