<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

use Gnango\Kernel\Error\PermissionDenied;

/** Who is calling, and for which shop. Built from the gateway's headers, never from the request body. */
final readonly class Actor
{
    public function __construct(public string $userId, public ?string $shopId, public Role $role)
    {
    }

    public function can(Permission $permission): bool
    {
        return in_array($permission, $this->role->permissions(), true);
    }

    public function require(Permission $permission): void
    {
        if (!$this->can($permission)) {
            throw new PermissionDenied("role '{$this->role->value}' lacks permission '{$permission->value}'");
        }
    }

    /** The shop the call is scoped to: every shop-level use case needs one. */
    public function shop(): string
    {
        if ($this->shopId === null) {
            throw new PermissionDenied('this call needs a shop');
        }

        return $this->shopId;
    }
}
