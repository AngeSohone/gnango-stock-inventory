<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/** Signs short-lived values (login state, selection ticket) so nothing is stored between the steps. */
interface Signer
{
    /** @param array<string, mixed> $payload */
    public function sign(array $payload, int $ttlSeconds): string;

    /** @return ?array<string, mixed> the payload, or null when forged, tampered with or expired */
    public function verify(string $token): ?array;
}
