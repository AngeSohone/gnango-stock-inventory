<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Security\Role;

final readonly class MemberAdded extends ShopEvent
{
    public function __construct(string $shopId, public string $userId, public string $email, public Role $role)
    {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.member.added.v1';
    }

    public function data(): array
    {
        return ['shop_id' => $this->shopId, 'user_id' => $this->userId, 'email' => $this->email, 'role' => $this->role->value];
    }
}
