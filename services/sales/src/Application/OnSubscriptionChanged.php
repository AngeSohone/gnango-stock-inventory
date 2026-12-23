<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Messaging\AsEventHandler;

#[AsEventHandler('account.subscription.changed.v1')]
final readonly class OnSubscriptionChanged
{
    public function __construct(private Projections $projections)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $this->projections->subscriptionChanged($envelope);
    }
}
