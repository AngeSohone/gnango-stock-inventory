<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Connect;

use Gnango\Account\Application\AccountProvisioner;

/** Test environment: new accounts get a fixed temporary password, those already known get none. */
final class FakeProvisioner implements AccountProvisioner
{
    public bool $enabled = false;
    /** @var list<string> */
    public array $existing = [];
    /** @var list<string> */
    public array $created = [];
    public bool $fails = false;

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function provision(string $email): ?string
    {
        if ($this->fails) {
            throw new \Gnango\Kernel\Error\UpstreamError('the identity server is unreachable', 'IDENTITY_UNAVAILABLE');
        }
        if (in_array($email, $this->existing, true)) {
            return null;
        }
        $this->created[] = $email;

        return 'Temp0rary1234Pwd';
    }
}
