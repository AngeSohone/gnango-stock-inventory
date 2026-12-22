<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Connect;

use Gnango\Account\Application\AccountProvisioner;

/** No identity-server credentials configured: invitees create their own account from the link. */
final class NoProvisioner implements AccountProvisioner
{
    public function enabled(): bool
    {
        return false;
    }

    public function provision(string $email): ?string
    {
        return null;
    }
}
