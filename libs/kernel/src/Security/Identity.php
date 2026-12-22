<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

/** Who is calling, before any shop is chosen: what the gateway read in the token. */
final readonly class Identity
{
    public function __construct(
        public string $userId,
        public ?string $email,
        public ?string $name,
        public bool $emailVerified,
        public bool $isAdmin,
    ) {
    }
}
