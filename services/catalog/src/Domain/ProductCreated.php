<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

final readonly class ProductCreated extends ProductEvent
{
    public function type(): string
    {
        return 'catalog.product.created.v1';
    }
}
