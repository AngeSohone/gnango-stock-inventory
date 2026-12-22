<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\VariantRef;

interface VariantRefRepository
{
    public function find(string $shopId, string $variantId): ?VariantRef;

    /** Inserts or replaces: catalog announces the whole product each time. */
    public function save(VariantRef $ref): void;
}
