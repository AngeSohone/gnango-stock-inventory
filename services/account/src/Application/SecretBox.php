<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

/** Encrypts the integration secrets at rest. */
interface SecretBox
{
    public function seal(string $plaintext): string;

    /** @throws \RuntimeException when no configured key opens it */
    public function open(string $ciphertext): string;
}
