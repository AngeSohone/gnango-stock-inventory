<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Messaging\AsEventHandler;

#[AsEventHandler('inventory.reservation.held.v1')]
#[AsEventHandler('inventory.reservation.refused.v1')]
final readonly class OnReservation
{
    public function __construct(private Projections $projections)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $this->projections->reservation($envelope);
    }
}
