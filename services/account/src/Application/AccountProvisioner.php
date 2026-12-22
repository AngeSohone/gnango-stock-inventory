<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

/** Creates the sign-in account of someone the platform invites (Keycloak). */
interface AccountProvisioner
{
    public function enabled(): bool;

    /** @return ?string the temporary password of a new account, null when the account already existed (or nothing is configured) */
    public function provision(string $email): ?string;
}
