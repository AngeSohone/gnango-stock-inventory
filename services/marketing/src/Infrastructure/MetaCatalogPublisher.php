<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Money\Money;
use Gnango\Marketing\Application\ChannelUnavailable;
use Gnango\Marketing\Application\Listing;
use Gnango\Marketing\Application\Post;
use Gnango\Marketing\Application\PublishResult;
use Gnango\Marketing\Application\SecretBox;
use Gnango\Marketing\Application\SocialPublisher;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\ShopProfile;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Graph API `/{catalog_id}/items_batch` with the shop's own access token (unsealed here, never logged). Facebook Shop, Instagram
 * Shopping and the WhatsApp Business catalogue all read a Meta catalogue: the channel only decides which catalogue id is used.
 */
final readonly class MetaCatalogPublisher implements SocialPublisher
{
    public const BATCH = 1000; // items per Meta call (the API accepts up to 5000)

    public function __construct(private SecretBox $secrets, private HttpClientInterface $client, private Clock $clock, private string $graphVersion = 'v21.0')
    {
    }

    public function needsShopToken(): bool
    {
        return true; // each shop's own access token (from the owner's sign-in), not a platform one
    }

    public function sandbox(): bool
    {
        return false;
    }

    public function publish(Channel $channel, string $targetId, ShopProfile $shop, array $posts): PublishResult
    {
        if (!in_array($channel, [Channel::FACEBOOK, Channel::WHATSAPP], true)) {
            throw new ChannelUnavailable("Meta does not publish to {$channel->value}");
        }
        $token = $shop->metaTokenSealed !== null ? $this->secrets->open($shop->metaTokenSealed) : null;
        if ($token === null || $token === '') {
            throw new ChannelUnavailable('this shop has no Meta connection yet: the owner connects it on the shop page');
        }
        if (!$shop->metaTokenUsable($this->clock->now())) {
            throw new ChannelUnavailable('the Meta connection expired: the owner reconnects on the shop page');
        }
        $published = [];
        $failed = [];
        foreach (array_chunk($posts, self::BATCH) as $chunk) { // a whole catalogue goes in several calls
            $requests = array_map(self::item(...), $chunk);
            [$status, $body] = Http::send($this->client, 'POST', "https://graph.facebook.com/{$this->graphVersion}/{$targetId}/items_batch", ['body' => [
                'access_token' => $token,
                'item_type' => 'PRODUCT_ITEM',
                'allow_upsert' => 'true',
                'requests' => json_encode($requests, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            ]], 'Meta');
            if ($status >= 400 || isset($body['error'])) {
                $error = is_array($body['error'] ?? null) ? $body['error'] : [];
                $message = is_string($error['message'] ?? null) ? $error['message'] : "HTTP {$status}";
                foreach ($chunk as $post) {
                    $failed[$post->item->variantId] = $message;
                }
            } else {
                // accepted for processing; Meta reports per-item problems later on the batch handle
                foreach ($chunk as $post) {
                    $published[$post->item->variantId] = self::retailerId($post);
                }
            }
        }

        return new PublishResult($published, $failed);
    }

    /** Meta catalogue price: major units and ISO currency, e.g. "15000 XOF", "24.90 EUR". */
    public static function price(Money $money): string
    {
        return $money->decimal().' '.$money->currency->value;
    }

    private static function retailerId(Post $post): string
    {
        return $post->item->sku !== null && $post->item->sku !== '' ? $post->item->sku : $post->item->variantId; // stable, so a second publication updates
    }

    /** @return array<string, mixed> */
    public static function item(Post $post): array
    {
        $listing = Listing::of($post->item, $post->link);
        $data = [
            'id' => self::retailerId($post),
            'title' => $listing->title,
            'description' => $listing->description,
            'availability' => 'in stock',
            'condition' => 'new',
            'price' => $listing->price !== null ? self::price($listing->price) : '',
            'link' => $listing->link, // Gnango payment page: quantity, then SPI QR code or card
            'image_link' => $listing->images[0] ?? '',
        ];
        if (count($listing->images) > 1) {
            $data['additional_image_link'] = array_slice($listing->images, 1);
        }
        if ($listing->quantity !== null) { // a reception's quantity; a product's own post leaves stock to Meta
            $data['quantity_to_sell_on_facebook'] = $listing->quantity;
        }
        if ($listing->brand !== null) {
            $data['brand'] = $listing->brand;
        }

        return ['method' => 'UPDATE', 'data' => $data];
    }
}
