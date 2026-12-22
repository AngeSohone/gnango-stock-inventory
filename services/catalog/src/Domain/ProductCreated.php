<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class ProductCreated implements DomainEvent
{
    /**
     * @param list<string>                                                                                     $skus
     * @param list<array{id: string, sku: string, name: ?string, price: array{amount: int, currency: string}}> $variants
     */
    public function __construct(public string $productId, public string $shopId, public string $name, public array $skus, public array $variants = [])
    {
    }

    public function type(): string
    {
        return 'catalog.product.created.v1';
    }

    public function subject(): string
    {
        return $this->productId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function data(): array
    {
        return ['product_id' => $this->productId, 'shop_id' => $this->shopId, 'name' => $this->name, 'skus' => $this->skus, 'variants' => $this->variants];
    }
}
