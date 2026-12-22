<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

/** A secret already encrypted by the application's SecretBox, with its masked hint. */
final readonly class SealedSecret
{
    public function __construct(public string $ciphertext, public string $hint)
    {
    }
}
