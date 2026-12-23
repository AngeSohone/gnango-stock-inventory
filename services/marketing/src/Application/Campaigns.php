<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Marketing\Domain\Campaign;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\MarketingError;
use Gnango\Marketing\Domain\Publication;
use Gnango\Marketing\Domain\ShopProfile;

/** Campaigns: read them, prepare them (reception, one product, the whole catalogue) and publish them on the social shops. */
final readonly class Campaigns
{
    public const MAX_PAGE = 100;

    public function __construct(
        private UnitOfWork $unitOfWork,
        private CampaignRepository $campaigns,
        private ProductRepository $products,
        private ShopRepository $shops,
        private Items $items,
        private OnSupplyReceived $received,
        private Publishers $publishers,
        private Settings $settings,
        private EventBus $events,
        private Clock $clock,
    ) {
    }

    /** @return list<ChannelState> */
    public function channels(Actor $actor): array
    {
        $actor->require(Permission::CATALOG_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => ChannelState::all($this->shops->get($shop), $this->publishers));
    }

    /** @return list<Campaign> */
    public function list(Actor $actor, ?string $supplyId = null, ?string $productId = null, bool $catalog = false, ?string $after = null, int $limit = 50): array
    {
        $actor->require(Permission::CATALOG_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $supplyId, $productId, $catalog, $after, $limit): array {
            if ($catalog) {
                $whole = $this->campaigns->forCatalog($shop);

                return $whole === null ? [] : [$this->items->refreshed($whole)];
            }
            if ($productId !== null) {
                $own = $this->campaigns->forProduct($shop, $productId);

                return $own === null ? [] : [$this->items->refreshed($own)];
            }
            if ($supplyId !== null) {
                $found = $this->campaigns->forSupply($shop, $supplyId);

                return $found === null ? [] : [$this->items->refreshed($found)];
            }

            return array_map($this->items->refreshed(...), $this->campaigns->search($shop, $after, max(1, min($limit, self::MAX_PAGE))));
        });
    }

    public function get(Actor $actor, string $id): Campaign
    {
        $actor->require(Permission::CATALOG_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): Campaign => $this->items->refreshed($this->campaigns->get($shop, $id) ?? throw new NotFound('campaign not found')));
    }

    /**
     * A campaign for a supply received before marketing listened (or whose event was missed). Idempotent: the supply's existing
     * campaign is returned unchanged.
     *
     * @param list<array{string, string, int}> $lines variant id, label, received quantity
     */
    public function prepareSupply(Actor $actor, string $supplyId, array $lines): Campaign
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $supplyId, $lines): Campaign {
            $existing = $this->campaigns->forSupply($shop, $supplyId);
            if ($existing !== null) {
                return $this->items->refreshed($existing);
            }
            $created = $this->received->draft($shop, $supplyId, $lines) ?? throw new MarketingError('nothing was received in this supply', 'NOTHING_TO_PUBLISH');

            return $this->items->refreshed($created);
        });
    }

    /** The whole catalogue as one post on the social channels. One campaign per shop (idempotent). */
    public function prepareCatalog(Actor $actor): Campaign
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId): Campaign {
            $existing = $this->campaigns->forCatalog($shopId);
            if ($existing !== null) {
                return $this->items->refreshed($existing);
            }
            $items = $this->items->catalogItems($shopId, $this->shops->get($shopId));
            if ($items === []) {
                throw new MarketingError('the catalogue has no active product yet', 'NOTHING_TO_PUBLISH');
            }
            $campaign = Campaign::forCatalog($shopId, $this->clock->now(), $items);
            $this->campaigns->add($campaign);
            $this->events->publish($campaign->pullEvents());

            return $campaign;
        });
    }

    /** A product's own post, whatever supply it came from. One campaign per product (idempotent). */
    public function prepareProduct(Actor $actor, string $productId): Campaign
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $productId): Campaign {
            $existing = $this->campaigns->forProduct($shopId, $productId);
            if ($existing !== null) {
                return $this->items->refreshed($existing);
            }
            $product = $this->products->get($shopId, $productId);
            if ($product === null || !$product->active) {
                throw new NotFound('product not found');
            }
            if ($product->variants === []) {
                throw new MarketingError('this product has no active variant', 'NOTHING_TO_PUBLISH');
            }
            $campaign = Campaign::forProduct($shopId, $productId, $this->clock->now(), $this->items->productItems($shopId, $this->shops->get($shopId), $product));
            $this->campaigns->add($campaign);
            $this->events->publish($campaign->pullEvents());

            return $campaign;
        });
    }

    /**
     * The owner's "Publier": each chosen channel gets the publishable products, each with its payment link. Products a social
     * shop would refuse (no price, no image) are reported, not sent.
     *
     * @param list<Channel> $channels
     */
    public function publish(Actor $actor, string $id, array $channels, int $expectedVersion): Campaign
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        if ($channels === []) {
            throw new MarketingError('choose at least one channel', 'NO_CHANNEL');
        }
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($actor, $shopId, $id, $channels, $expectedVersion): Campaign {
            $campaign = $this->campaigns->get($shopId, $id) ?? throw new NotFound('campaign not found');
            if ($campaign->version() !== $expectedVersion) {
                throw new VersionConflict('the campaign changed meanwhile');
            }
            $shop = $this->shops->get($shopId) ?? new ShopProfile($shopId);
            $this->items->refreshed($campaign); // saved below: the campaign keeps what was actually posted
            $items = $campaign->publishable();
            if ($items === []) {
                throw new MarketingError('no product of this supply has both a price and a photo', 'NOTHING_TO_PUBLISH');
            }
            $seen = [];
            foreach ($channels as $channel) {
                if (isset($seen[$channel->value])) {
                    continue;
                }
                $seen[$channel->value] = true;
                if (!$shop->includes($channel)) {
                    throw new MarketingError("{$channel->value} is not included in the shop's plan", 'CHANNEL_NOT_INCLUDED');
                }
                $target = $shop->target($channel);
                if ($target === null || $target === '') {
                    throw new MarketingError("no {$channel->value} account is linked to this shop yet", 'CHANNEL_NOT_LINKED');
                }
                $publisher = $this->publishers->get($channel) ?? throw new MarketingError("publishing on {$channel->value} is not available yet", 'CHANNEL_UNAVAILABLE');
                $known = $campaign->lastPublication($channel)->published ?? [];
                $posts = array_map(fn ($item): Post => new Post($item, Listing::paymentLink($this->settings->storefrontUrl, $campaign, $item), $known[$item->variantId] ?? null), $items);
                try {
                    $result = $publisher->publish($channel, $target, $shop, $posts);
                } catch (ChannelUnavailable $e) {
                    throw new MarketingError($e->getMessage(), 'CHANNEL_UNAVAILABLE');
                }
                $campaign->recordPublication(new Publication($channel, $this->clock->now(), $actor->userId, $result->published, $result->failed, $publisher->sandbox()));
            }
            $this->campaigns->save($campaign);
            $this->events->publish($campaign->pullEvents());

            return $campaign;
        });
    }
}
