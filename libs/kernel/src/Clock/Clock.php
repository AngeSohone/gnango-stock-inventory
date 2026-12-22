<?php

declare(strict_types=1);

namespace Gnango\Kernel\Clock;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
