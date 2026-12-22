<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\VariantRefRepository;
use Gnango\Inventory\Domain\VariantRef;

final class InMemoryVariantRefRepository implements VariantRefRepository
{
    /** @var array<string, VariantRef> */
    private array $refs = [];

    public function save(VariantRef $ref): void
    {
        $this->refs[$ref->variantId] = $ref;
    }

    public function find(string $shopId, string $variantId): ?VariantRef
    {
        $ref = $this->refs[$variantId] ?? null;

        return $ref !== null && $ref->shopId === $shopId ? $ref : null;
    }
}
