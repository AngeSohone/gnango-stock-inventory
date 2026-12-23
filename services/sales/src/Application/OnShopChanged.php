<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Messaging\AsEventHandler;

#[AsEventHandler('account.shop.created.v1')]
#[AsEventHandler('account.shop.updated.v1')]
final readonly class OnShopChanged
{
    public function __construct(private Projections $projections)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $this->projections->shopChanged($envelope);
    }
}
