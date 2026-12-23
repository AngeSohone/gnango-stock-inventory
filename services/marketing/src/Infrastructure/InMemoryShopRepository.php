<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Marketing\Application\ShopRepository;
use Gnango\Marketing\Domain\ShopProfile;

final class InMemoryShopRepository implements ShopRepository
{
    /** @var array<string, ShopProfile> */
    private array $shops = [];

    public function get(string $shopId): ?ShopProfile
    {
        return $this->shops[$shopId] ?? null;
    }

    public function lock(string $shopId): ShopProfile
    {
        return $this->shops[$shopId] ??= new ShopProfile($shopId);
    }

    public function save(ShopProfile $shop): void
    {
        foreach ($this->shops as $other) {
            if ($other->shopId !== $shop->shopId) {
                foreach ([[$shop->facebookCatalogId, $other->facebookCatalogId], [$shop->whatsappCatalogId, $other->whatsappCatalogId], [$shop->tiktokShopId, $other->tiktokShopId]] as [$mine, $theirs]) {
                    if ($mine !== null && $mine === $theirs) {
                        throw new AlreadyExists('this catalogue or TikTok shop is already linked to another Gnango shop', 'SOCIAL_ACCOUNT_TAKEN');
                    }
                }
            }
        }
        $this->shops[$shop->shopId] = $shop;
    }

    public function expiringMetaTokens(\DateTimeImmutable $before): array
    {
        return array_values(array_map(static fn (ShopProfile $s): string => $s->shopId, array_filter($this->shops, static fn (ShopProfile $s): bool => $s->metaTokenSealed !== null && $s->metaTokenExpiresAt !== null && $s->metaTokenExpiresAt < $before)));
    }

    public function expiringTiktokTokens(\DateTimeImmutable $before): array
    {
        return array_values(array_map(static fn (ShopProfile $s): string => $s->shopId, array_filter($this->shops, static fn (ShopProfile $s): bool => $s->tiktokTokenSealed !== null && $s->tiktokTokenExpiresAt !== null && $s->tiktokTokenExpiresAt < $before)));
    }

    public function holdersOf(array $externalIds): array
    {
        return array_values(array_map(static fn (ShopProfile $s): string => $s->shopId, array_filter($this->shops, static fn (ShopProfile $s): bool => array_intersect($s->linkedIds(), $externalIds) !== [])));
    }
}
