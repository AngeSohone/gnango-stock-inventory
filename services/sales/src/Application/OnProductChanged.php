<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Messaging\AsEventHandler;

#[AsEventHandler('catalog.product.created.v1')]
#[AsEventHandler('catalog.product.updated.v1')]
#[AsEventHandler('catalog.product.archived.v1')]
final readonly class OnProductChanged
{
    public function __construct(private Projections $projections)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $this->projections->productChanged($envelope);
    }
}
