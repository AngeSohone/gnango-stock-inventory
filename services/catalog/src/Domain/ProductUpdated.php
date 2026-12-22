<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

final readonly class ProductUpdated extends ProductEvent
{
    public function type(): string
    {
        return 'catalog.product.updated.v1';
    }
}
