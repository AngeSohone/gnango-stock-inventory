<?php

declare(strict_types=1);

namespace Gnango\Kernel\Tests;

use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Kernel\Security\Role;
use PHPUnit\Framework\TestCase;

final class ActorTest extends TestCase
{
    public function testOwnerWritesTheCatalogueAndVendorOnlyReadsIt(): void
    {
        $owner = new Actor('u1', 's1', Role::OWNER);
        $vendor = new Actor('u2', 's1', Role::VENDOR);
        self::assertTrue($owner->can(Permission::CATALOG_WRITE));
        self::assertTrue($vendor->can(Permission::CATALOG_READ));
        $this->expectException(PermissionDenied::class);
        $vendor->require(Permission::CATALOG_WRITE);
    }

    public function testAdminHasNoShop(): void
    {
        $this->expectException(PermissionDenied::class);
        (new Actor('u1', null, Role::ADMIN))->shop();
    }
}
