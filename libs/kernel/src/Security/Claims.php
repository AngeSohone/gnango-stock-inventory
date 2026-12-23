<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

/** What a verified Keycloak access token says about the caller. */
final readonly class Claims
{
    /** @param list<string> $realmRoles */
    public function __construct(
        public string $subject,
        public ?string $email = null,
        public ?string $name = null,
        public array $realmRoles = [],
        public bool $emailVerified = false,
    ) {
    }

    public function isAdmin(): bool
    {
        return in_array(Role::ADMIN->value, $this->realmRoles, true);
    }
}
