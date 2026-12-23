<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Money\Money;
use Gnango\Marketing\Domain\Campaign;
use Gnango\Marketing\Domain\CampaignItem;

/** A product listing as the social shops receive it: one source for publishing and for the owner's preview. */
final readonly class Listing
{
    public const TITLE_MAX = 150; // Meta catalogue limits (TikTok Shop's are wider)
    public const DESCRIPTION_MAX = 5000;
    public const BRAND_MAX = 100;
    public const IMAGES_MAX = 4; // main + 3 additional

    /** @param list<string> $images main first */
    public function __construct(
        public string $title,
        public string $description,
        public ?string $brand,
        public ?Money $price,
        public array $images,
        public string $link,
        public ?int $quantity,
    ) {
    }

    public static function of(CampaignItem $item, string $link): self
    {
        $images = $item->images !== [] ? $item->images : ($item->image !== null && $item->image !== '' ? [$item->image] : []);
        $description = $item->description !== null && $item->description !== '' ? $item->description : $item->title;

        return new self(
            mb_substr($item->title, 0, self::TITLE_MAX),
            mb_substr($description, 0, self::DESCRIPTION_MAX),
            $item->brand !== null && $item->brand !== '' ? mb_substr($item->brand, 0, self::BRAND_MAX) : null,
            $item->price,
            array_slice($images, 0, self::IMAGES_MAX),
            $link,
            $item->quantity,
        );
    }

    /** The Gnango payment page of a posted variant; `c` attributes the sale to the campaign. */
    public static function paymentLink(string $storefrontUrl, Campaign $campaign, CampaignItem $item): string
    {
        return rtrim($storefrontUrl, '/')."/p/{$campaign->shopId}/{$item->productId}?v={$item->variantId}&c={$campaign->id}";
    }
}
