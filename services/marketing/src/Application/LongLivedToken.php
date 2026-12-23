<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/** The shop's own publishing token: the short user token exchanged for one that lasts weeks. */
final readonly class LongLivedToken
{
    public function __construct(public string $token, public \DateTimeImmutable $expiresAt)
    {
    }
}
