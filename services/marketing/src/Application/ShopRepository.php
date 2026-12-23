<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\ShopProfile;

interface ShopRepository
{
    public function get(string $shopId): ?ShopProfile;

    /**
     * The profile, created empty if missing, locked until commit: concurrent projections of one shop (name from
     * account.shop.*, features from account.subscription.*) never overwrite each other.
     */
    public function lock(string $shopId): ShopProfile;

    /** Stores the profile as it is (the version is the use case's to move). A catalogue or TikTok shop already linked elsewhere is SOCIAL_ACCOUNT_TAKEN. */
    public function save(ShopProfile $shop): void;

    /** @return list<string> shops whose sign-in token ends before `$before` (a system unit of work) */
    public function expiringMetaTokens(\DateTimeImmutable $before): array;

    /** @return list<string> shops whose TikTok access token ends before `$before` (a system unit of work) */
    public function expiringTiktokTokens(\DateTimeImmutable $before): array;

    /**
     * @param list<string> $externalIds
     *
     * @return list<string> the shops already linked to one of these catalogue / TikTok shop ids (a system unit of work: it looks across shops)
     */
    public function holdersOf(array $externalIds): array;
}
