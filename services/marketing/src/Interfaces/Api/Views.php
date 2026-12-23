<?php

declare(strict_types=1);

namespace Gnango\Marketing\Interfaces\Api;

use Gnango\Marketing\Application\ChannelState;
use Gnango\Marketing\Application\Listing;
use Gnango\Marketing\Application\SocialOption;
use Gnango\Marketing\Domain\Campaign;
use Gnango\Marketing\Domain\CampaignItem;
use Gnango\Marketing\Domain\Comment;
use Gnango\Marketing\Domain\Publication;
use Gnango\Marketing\Domain\ShopProfile;
use Gnango\Marketing\Domain\SocialPost;

/** How marketing's things look on the wire. */
final class Views
{
    /** @return array<string, mixed> */
    public static function campaign(Campaign $campaign, string $storefrontUrl): array
    {
        $links = [];
        $listings = [];
        foreach ($campaign->items as $item) {
            if ($item->productId !== null) {
                $links[$item->variantId] = Listing::paymentLink($storefrontUrl, $campaign, $item);
                $listings[$item->variantId] = self::listing(Listing::of($item, $links[$item->variantId]));
            }
        }

        return [
            'id' => $campaign->id,
            'supply_id' => $campaign->supplyId,
            'product_id' => $campaign->productId,
            'catalog' => $campaign->catalog,
            'created_at' => $campaign->createdAt->format(\DATE_ATOM),
            'status' => $campaign->status()->value,
            'items' => array_map(static fn (CampaignItem $i): array => [
                'variant_id' => $i->variantId,
                'product_id' => $i->productId,
                'title' => $i->title,
                'quantity' => $i->quantity,
                'price' => $i->price?->toArray(),
                'image' => $i->image,
                'product_version' => $i->productVersion,
                'problems' => $i->problems(),
            ], $campaign->items),
            'publications' => array_map(static fn (Publication $p): array => [
                'channel' => $p->channel->value,
                'published_at' => $p->publishedAt->format(\DATE_ATOM),
                'published' => count($p->published),
                'failed' => (object) $p->failed,
                'sandbox' => $p->sandbox,
            ], $campaign->publications()),
            'links' => (object) $links,
            'listings' => (object) $listings,
            'version' => $campaign->version(),
        ];
    }

    /** @return array<string, mixed> */
    private static function listing(Listing $l): array
    {
        return ['title' => $l->title, 'description' => $l->description, 'brand' => $l->brand, 'price' => $l->price?->toArray(), 'images' => $l->images, 'link' => $l->link];
    }

    /**
     * @param list<ChannelState> $states
     *
     * @return array<string, mixed>
     */
    public static function shopChannels(ShopProfile $shop, array $states, ?string $sharing = null): array
    {
        $verified = $shop->loginVerified;
        sort($verified);

        return [
            'facebook_catalog_id' => $shop->facebookCatalogId,
            'whatsapp_catalog_id' => $shop->whatsappCatalogId,
            'tiktok_shop_id' => $shop->tiktokShopId,
            'whatsapp_channel_id' => $shop->whatsappChannelId,
            'social_profiles' => (object) $shop->socialProfiles,
            'shop_id' => $shop->shopId,
            'channels' => array_map(self::channel(...), $states),
            'verified_channels' => $verified,
            'whatsapp_group_link' => $shop->whatsappGroupLink,
            'meta_token_set' => $shop->metaTokenSealed !== null && $shop->metaTokenSealed !== '',
            'meta_token_hint' => $shop->metaTokenHint,
            'meta_token_expires_at' => $shop->metaTokenExpiresAt?->format(\DATE_ATOM),
            'version' => $shop->version,
            'sharing' => $sharing,
        ];
    }

    /** @return array<string, mixed> */
    public static function channel(ChannelState $s): array
    {
        return ['channel' => $s->channel->value, 'included' => $s->included, 'linked' => $s->linked, 'available' => $s->available, 'sandbox' => $s->sandbox];
    }

    /** @return array<string, mixed> */
    public static function space(ShopProfile $shop): array
    {
        return ['connected' => $shop->networksConnected(), 'page_name' => $shop->pageName, 'instagram_name' => $shop->instagramName];
    }

    /** @return array<string, mixed> */
    public static function post(SocialPost $post): array
    {
        return $post->toArray();
    }

    /** @return array<string, mixed> */
    public static function comment(Comment $comment): array
    {
        return $comment->toArray();
    }

    /** @return array<string, mixed> */
    public static function option(SocialOption $option): array
    {
        return $option->toArray();
    }
}
