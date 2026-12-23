<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/** Encrypts a short-lived secret so it can ride in the ticket without the browser reading it. */
interface Sealer
{
    public function seal(string $secret): string;

    public function open(string $sealed, int $ttlSeconds): ?string;
}
