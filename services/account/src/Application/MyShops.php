<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Role;

/** The shops a user belongs to, with their role in each (an inactive member sees none). */
final readonly class MyShops
{
    public function __construct(private ShopRepository $shops, private UnitOfWork $unitOfWork)
    {
    }

    /** @return list<array{shop: Shop, role: Role}> */
    public function __invoke(string $userId): array
    {
        $found = [];
        foreach ($this->unitOfWork->system(fn (): array => $this->shops->forUser($userId)) as $shop) {
            $role = $shop->roleOf($userId);
            if ($role !== null) {
                $found[] = ['shop' => $shop, 'role' => $role];
            }
        }

        return $found;
    }
}
