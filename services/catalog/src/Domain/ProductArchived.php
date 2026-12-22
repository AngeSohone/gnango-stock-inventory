<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;

final readonly class ProductArchived implements DomainEvent, Versioned
{
    /** @param list<string> $variantIds */
    public function __construct(public string $productId, public string $shopId, public int $version, public array $variantIds)
    {
    }

    public function type(): string
    {
        return 'catalog.product.archived.v1';
    }

    public function subject(): string
    {
        return $this->productId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return ['product_id' => $this->productId, 'shop_id' => $this->shopId, 'variant_ids' => $this->variantIds];
    }
}
