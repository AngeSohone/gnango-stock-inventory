<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class OpeningStockDeclared implements DomainEvent
{
    /** @param list<array{variant_id: string, quantity: ?int, unit_cost: ?array{amount: int, currency: string}}> $lines */
    public function __construct(public string $productId, public string $shopId, public array $lines)
    {
    }

    public function type(): string
    {
        return 'catalog.product.opening-stock.v1';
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
        return ['product_id' => $this->productId, 'shop_id' => $this->shopId, 'lines' => $this->lines];
    }
}
