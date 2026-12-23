<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/** Seals the shops' network access tokens at rest (libsodium keys from settings). */
interface SecretBox
{
    public function seal(string $plaintext): string;

    /** null when no configured key opens it */
    public function open(string $sealed): ?string;
}
