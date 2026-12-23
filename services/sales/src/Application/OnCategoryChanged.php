<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Messaging\AsEventHandler;

#[AsEventHandler('catalog.category.upserted.v1')]
final readonly class OnCategoryChanged
{
    public function __construct(private Projections $projections)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $this->projections->categoryChanged($envelope);
    }
}
