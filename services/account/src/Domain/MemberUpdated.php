<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Security\Role;

final readonly class MemberUpdated extends ShopEvent
{
    public function __construct(string $shopId, public string $userId, public Role $role, public bool $active)
    {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.member.updated.v1';
    }

    public function data(): array
    {
        return ['shop_id' => $this->shopId, 'user_id' => $this->userId, 'role' => $this->role->value, 'active' => $this->active];
    }
}
