<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Identity;
use Gnango\Kernel\Security\Permission;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\MarketingError;
use Gnango\Marketing\Domain\ShopProfile;

/** The social accounts of a shop: seen by its owner and by a platform admin, linked by the admin, unlinked by the owner. */
final readonly class Channels
{
    public const META_TOKEN = '/^[A-Za-z0-9_\-|.]{20,600}$/';

    public function __construct(private UnitOfWork $unitOfWork, private ShopRepository $shops, private SecretBox $secrets)
    {
    }

    public function own(Actor $actor): ShopProfile
    {
        $actor->require(Permission::CHANNELS_MANAGE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): ShopProfile => $this->shops->get($shop) ?? new ShopProfile($shop));
    }

    public function forAdmin(Identity $operator, string $shopId): ShopProfile
    {
        self::requireAdmin($operator);

        return $this->unitOfWork->transactional($shopId, fn (): ShopProfile => $this->shops->get($shopId) ?? new ShopProfile($shopId));
    }

    /**
     * Platform admin, from the admin console (support). Gnango's platform credentials publish into whatever catalogue is linked,
     * so a catalogue or TikTok shop belongs to one Gnango shop only: otherwise one owner could publish into another shop's
     * catalogue.
     *
     * @param ?array<string, ?string> $socialProfiles
     */
    public function link(Identity $operator, string $shopId, ?string $facebookCatalogId, ?string $whatsappCatalogId, ?string $tiktokShopId, ?string $whatsappChannelId = null, ?array $socialProfiles = null, ?string $metaAccessToken = null): ShopProfile
    {
        self::requireAdmin($operator);
        $probe = new ShopProfile($shopId);
        $probe->link($facebookCatalogId, $whatsappCatalogId, $tiktokShopId, $whatsappChannelId, $socialProfiles); // validates and cleans them
        $this->ensureUnclaimed($shopId, $probe->linkedIds());

        // a race between two shops claiming the same id at once ends on the unique indexes
        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $facebookCatalogId, $whatsappCatalogId, $tiktokShopId, $whatsappChannelId, $socialProfiles, $metaAccessToken): ShopProfile {
            $shop = $this->shops->lock($shopId);
            $shop->link($facebookCatalogId, $whatsappCatalogId, $tiktokShopId, $whatsappChannelId, $socialProfiles);
            $this->applyMetaToken($shop, $metaAccessToken);
            ++$shop->version;
            $this->shops->save($shop);

            return $shop;
        });
    }

    public function unlink(Actor $actor, Channel $channel, int $expectedVersion): ShopProfile
    {
        $actor->require(Permission::CHANNELS_MANAGE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $channel, $expectedVersion): ShopProfile {
            $shop = $this->shops->lock($shopId);
            if ($shop->version !== $expectedVersion) {
                throw new VersionConflict('the social accounts changed meanwhile');
            }
            $shop->detach($channel);
            ++$shop->version;
            $this->shops->save($shop);

            return $shop;
        });
    }

    /** The WhatsApp group (invite link) the shop tests its posts in. Not a catalogue link: the version does not move. */
    public function setWhatsappGroup(Actor $actor, ?string $link): ShopProfile
    {
        $actor->require(Permission::CHANNELS_MANAGE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $link): ShopProfile {
            $shop = $this->shops->lock($shopId);
            $shop->setWhatsappGroup($link);
            $this->shops->save($shop);

            return $shop;
        });
    }

    /**
     * A catalogue or TikTok shop belongs to one Gnango shop only. Outside any unit of work: it looks across shops.
     *
     * @param list<string> $externalIds
     */
    public function ensureUnclaimed(string $shopId, array $externalIds): void
    {
        if ($externalIds === []) {
            return;
        }
        $taken = array_diff($this->unitOfWork->system(fn (): array => $this->shops->holdersOf($externalIds)), [$shopId]);
        if ($taken !== []) {
            throw new AlreadyExists('this catalogue or TikTok shop is already linked to another Gnango shop', 'SOCIAL_ACCOUNT_TAKEN');
        }
    }

    /** null leaves the stored token alone; an empty value removes it; anything else replaces it (sealed). */
    private function applyMetaToken(ShopProfile $shop, ?string $token): void
    {
        if ($token === null) {
            return;
        }
        $cleaned = trim($token);
        if ($cleaned === '') {
            $shop->setMetaToken(null, null);

            return;
        }
        if (preg_match(self::META_TOKEN, $cleaned) !== 1) {
            throw MarketingError::invalidAccount('meta_access_token does not look like a Meta access token', 'meta_access_token');
        }
        $shop->setMetaToken($this->secrets->seal($cleaned), '…'.substr($cleaned, -4));
    }

    private static function requireAdmin(Identity $operator): void
    {
        if (!$operator->isAdmin) {
            throw new PermissionDenied('platform administrators only');
        }
    }
}
