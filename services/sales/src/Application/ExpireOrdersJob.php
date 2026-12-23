<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Messaging\PeriodicJob;

/** Every minute: an order not paid in time gives its units back. */
final readonly class ExpireOrdersJob implements PeriodicJob
{
    public function __construct(private OrderDesk $desk)
    {
    }

    public function intervalSeconds(): int
    {
        return 60;
    }

    public function __invoke(): int
    {
        return $this->desk->expireOverdue();
    }
}
