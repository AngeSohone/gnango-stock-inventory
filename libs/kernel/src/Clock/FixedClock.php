<?php

declare(strict_types=1);

namespace Gnango\Kernel\Clock;

final class FixedClock implements Clock
{
    public function __construct(private \DateTimeImmutable $at)
    {
    }

    public function now(): \DateTimeImmutable
    {
        return $this->at;
    }

    public function advance(string $interval): void
    {
        $this->at = $this->at->modify($interval);
    }
}
