<?php

declare(strict_types=1);

namespace Gnango\Kernel\Event;

/** An event that carries the version of what it describes: a consumer ignores one that arrives after a newer state (`aggregateversion` extension). */
interface Versioned
{
    public function aggregateVersion(): int;
}
