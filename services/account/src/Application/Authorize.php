<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Persistence\UnitOfWork;

/** The gateway asks for every request: may this user act in this shop, as what, with which features of the plan? */
final readonly class Authorize
{
    /** What a member still reaches in a blocked shop: their plan, paying for it, who they are. */
    private const OPEN_WHEN_BLOCKED = ['/api/v1/shop/subscription', '/api/v1/shop/billing', '/api/v1/me', '/api/v1/authz'];

    public function __construct(private ShopRepository $shops, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    /** @return array<string, mixed> */
    public function __invoke(string $userId, string $shopId): array
    {
        $shop = $this->unitOfWork->transactional($shopId, fn (): ?Shop => $this->shops->get($shopId));
        $role = $shop?->roleOf($userId);
        if ($shop === null || $role === null) {
            throw new PermissionDenied('you are not an active member of this shop');
        }
        $now = $this->clock->now();
        $status = $shop->statusAt($now);

        return [
            'user_id' => $userId,
            'shop_id' => $shopId,
            'role' => $role->value,
            'permissions' => array_map(static fn ($p): string => $p->value, $role->permissions()),
            'plan' => $shop->plan()->value,
            'status' => $status->value,
            'blocked' => $status->blocked(),
            'features' => $shop->featuresAt($now),
        ];
    }

    public static function reachableWhenBlocked(string $method, string $uri): bool
    {
        $path = rtrim(explode('?', $uri, 2)[0], '/');
        if (strtoupper($method) === 'GET' && $path === '/api/v1/shop') {
            return true;
        }
        foreach (self::OPEN_WHEN_BLOCKED as $open) {
            if ($path === $open || str_starts_with($path, $open.'/')) {
                return true;
            }
        }

        return false;
    }
}
