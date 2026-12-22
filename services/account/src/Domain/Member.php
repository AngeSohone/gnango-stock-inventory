<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Security\Role;

final readonly class Member
{
    public function __construct(public string $userId, public string $email, public Role $role, public bool $active = true)
    {
    }

    /** @return array{user_id: string, email: string, role: string, active: bool} */
    public function toArray(): array
    {
        return ['user_id' => $this->userId, 'email' => $this->email, 'role' => $this->role->value, 'active' => $this->active];
    }
}
