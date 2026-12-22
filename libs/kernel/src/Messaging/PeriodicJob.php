<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

/** Work a service's worker repeats on a timer (publishing scheduled posts, expiring things): found by autoconfiguration. */
interface PeriodicJob
{
    public function intervalSeconds(): int;

    /** @return int how many things it did (the worker idles only when nothing was done) */
    public function __invoke(): int;
}
