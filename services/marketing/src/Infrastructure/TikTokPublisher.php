<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Clock\Clock;
use Gnango\Marketing\Application\ChannelUnavailable;
use Gnango\Marketing\Application\Listing;
use Gnango\Marketing\Application\Post;
use Gnango\Marketing\Application\PublishResult;
use Gnango\Marketing\Application\SecretBox;
use Gnango\Marketing\Application\SocialPublisher;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\ShopProfile;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * TikTok Shop publisher (Partner API 202309): products and the whole catalogue, with the shop's own seller token (from the owner's
 * sign-in), on the shop the owner linked.
 *
 * Per product group (all the variants of a Gnango product become the SKUs of one TikTok product): photos are downloaded and
 * uploaded to TikTok, the category is recommended by TikTok from the title and photos, the product is created (or updated when it
 * was published before), in the shop's first sales warehouse. A product whose stock is unknown (a product or catalogue post:
 * marketing does not follow stock) is saved as a DRAFT in the Seller Center for the owner to set the stock and list; a reception's
 * post lists with its quantity. Platform defaults (TIKTOK_DEFAULT_*) give the parcel's weight and size, which TikTok requires.
 */
final readonly class TikTokPublisher implements SocialPublisher
{
    public const IMAGES_PER_PRODUCT = 4;

    public function __construct(
        private HttpClientInterface $client,
        private Clock $clock,
        private SecretBox $secrets,
        private string $appKey,
        private string $appSecret,
        private string $apiUrl = 'https://open-api.tiktokglobalshop.com',
        private int $weightGrams = 500,
        private int $lengthCm = 20,
        private int $widthCm = 15,
        private int $heightCm = 10,
    ) {
    }

    public function needsShopToken(): bool
    {
        return true;
    }

    public function sandbox(): bool
    {
        return false;
    }

    public function publish(Channel $channel, string $targetId, ShopProfile $shop, array $posts): PublishResult
    {
        if ($channel !== Channel::TIKTOK) {
            throw new ChannelUnavailable("TikTok does not publish to {$channel->value}");
        }
        $token = $this->token($shop);
        $groups = [];
        foreach ($posts as $post) {
            $groups[$post->item->productId ?? $post->item->variantId][] = $post;
        }
        try {
            $cipher = $this->cipher($token, $targetId);
            $warehouse = $this->warehouse($token, $cipher);
        } catch (TikTokRefused $e) {
            throw new ChannelUnavailable("TikTok refused the connection: {$e->getMessage()}");
        }
        $published = [];
        $failed = [];
        foreach ($groups as $group) {
            try {
                $productId = $this->product($token, $cipher, $warehouse, $group);
                foreach ($group as $post) {
                    $published[$post->item->variantId] = $productId;
                }
            } catch (TikTokRefused $e) {
                foreach ($group as $post) {
                    $failed[$post->item->variantId] = $e->getMessage();
                }
            }
        }

        return new PublishResult($published, $failed);
    }

    private function token(ShopProfile $shop): string
    {
        $bundle = $shop->tiktokTokenSealed !== null ? $this->secrets->open($shop->tiktokTokenSealed) : null;
        if ($bundle === null || $bundle === '') {
            throw new ChannelUnavailable('this shop has no TikTok connection yet: the owner connects it');
        }
        if (!$shop->tiktokTokenUsable($this->clock->now())) {
            throw new ChannelUnavailable('the TikTok connection expired: the owner reconnects on the shop page');
        }
        $decoded = json_decode($bundle, true);
        if (!is_array($decoded) || !is_string($decoded['a'] ?? null)) {
            throw new ChannelUnavailable('the TikTok connection is unreadable: the owner reconnects');
        }

        return $decoded['a'];
    }

    /**
     * One signed call.
     *
     * @param ?array<string, mixed>          $body
     * @param ?array{string, string, string} $file name, bytes, mime
     *
     * @return array<mixed>
     */
    private function call(string $method, string $path, string $token, ?string $cipher = null, ?array $body = null, ?array $file = null): array
    {
        $params = ['app_key' => $this->appKey, 'timestamp' => (string) $this->clock->now()->getTimestamp()];
        if ($cipher !== null && $cipher !== '') {
            $params['shop_cipher'] = $cipher;
        }
        $raw = $body !== null ? json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) : '';
        $params['sign'] = TikTokSigner::sign($this->appSecret, $path, $params, $raw);
        $headers = ['x-tts-access-token' => $token];
        $options = ['query' => $params, 'timeout' => 30];
        if ($file !== null) {
            $boundary = bin2hex(random_bytes(12));
            [$name, $bytes, $mime] = $file;
            $headers['content-type'] = "multipart/form-data; boundary={$boundary}";
            $options['body'] = "--{$boundary}\r\nContent-Disposition: form-data; name=\"use_case\"\r\n\r\nMAIN_IMAGE\r\n--{$boundary}\r\nContent-Disposition: form-data; name=\"data\"; filename=\"{$name}\"\r\nContent-Type: {$mime}\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";
        } else {
            $headers['content-type'] = 'application/json';
            if ($raw !== '') {
                $options['body'] = $raw;
            }
        }
        $options['headers'] = $headers;
        try {
            $response = $this->client->request($method, $this->apiUrl.$path, $options);
            $status = $response->getStatusCode();
            $answer = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface $e) {
            throw new ChannelUnavailable('TikTok is unreachable: '.(new \ReflectionClass($e))->getShortName());
        }
        if ($status >= 400 || !is_array($answer) || !in_array($answer['code'] ?? null, [0, null], true)) {
            throw new TikTokRefused(mb_substr((string) (is_array($answer) ? ($answer['message'] ?? "HTTP {$status}") : "HTTP {$status}"), 0, 200));
        }

        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    private function cipher(string $token, string $shopId): string
    {
        $data = $this->call('GET', '/authorization/202309/shops', $token);
        foreach (is_array($data['shops'] ?? null) ? $data['shops'] : [] as $s) {
            if ((string) ($s['id'] ?? '') === $shopId && ($s['cipher'] ?? '') !== '') {
                return (string) $s['cipher'];
            }
        }
        throw new TikTokRefused('the linked TikTok shop is not authorised for Gnango any more');
    }

    private function warehouse(string $token, string $cipher): string
    {
        $data = $this->call('GET', '/logistics/202309/warehouses', $token, $cipher);
        $found = array_values(array_filter(is_array($data['warehouses'] ?? null) ? $data['warehouses'] : [], static fn (mixed $w): bool => is_array($w) && ($w['id'] ?? '') !== ''));
        $sales = array_values(array_filter($found, static fn (array $w): bool => ($w['type'] ?? null) === 'SALES_WAREHOUSE')) ?: $found;
        if ($sales === []) {
            throw new TikTokRefused('the TikTok shop has no warehouse: create one in the Seller Center');
        }

        return (string) $sales[0]['id'];
    }

    private function upload(string $token, string $url): string
    {
        try {
            $image = $this->client->request('GET', $url, ['timeout' => 30]);
            if ($image->getStatusCode() >= 400) {
                throw new TikTokRefused('photo not readable: '.mb_substr($url, 0, 80));
            }
            $bytes = $image->getContent();
            $mime = trim(explode(';', $image->getHeaders(false)['content-type'][0] ?? 'image/jpeg')[0]);
        } catch (ExceptionInterface) {
            throw new TikTokRefused('photo not readable: '.mb_substr($url, 0, 80));
        }
        $name = explode('?', basename($url))[0] ?: 'photo.jpg';
        $data = $this->call('POST', '/product/202309/images/upload', $token, file: [$name, $bytes, $mime]);
        if (($data['uri'] ?? '') === '') {
            throw new TikTokRefused('TikTok gave no photo reference');
        }

        return (string) $data['uri'];
    }

    /** @param list<Post> $group */
    private function product(string $token, string $cipher, string $warehouse, array $group): string
    {
        $first = Listing::of($group[0]->item, $group[0]->link);
        if ($first->images === [] || $first->price === null) {
            throw new TikTokRefused('a TikTok product needs a photo and a price');
        }
        $uris = array_map(fn (string $u): string => $this->upload($token, $u), array_slice($first->images, 0, self::IMAGES_PER_PRODUCT));
        $category = $this->call('POST', '/product/202309/categories/recommend', $token, $cipher, [
            'product_title' => $first->title,
            'description' => $first->description,
            'images' => array_map(static fn (string $u): array => ['uri' => $u], $uris),
        ]);
        $leaf = ($category['leaf_category']['id'] ?? null) ?: ($category['category_id'] ?? null);
        if ($leaf === null || $leaf === '') {
            throw new TikTokRefused('TikTok found no category for this product: refine its title or description');
        }
        $counted = array_filter($group, static fn (Post $p): bool => $p->item->quantity === null) === [];
        $skus = [];
        foreach ($group as $post) {
            $listing = Listing::of($post->item, $post->link);
            $price = $listing->price ?? $first->price;
            $sku = [
                'seller_sku' => mb_substr($post->item->sku !== null && $post->item->sku !== '' ? $post->item->sku : $post->item->variantId, 0, 50),
                'price' => ['amount' => number_format($price->amount / (10 ** $price->currency->exponent()), 2, '.', ''), 'currency' => $price->currency->value],
                'inventory' => [['warehouse_id' => $warehouse, 'quantity' => $post->item->quantity ?? 0]],
            ];
            if (count($group) > 1) {
                $sku['sales_attributes'] = [['name' => 'Variante', 'value_name' => mb_substr($listing->title, 0, 50)]];
            }
            $skus[] = $sku;
        }
        $body = [
            'title' => mb_substr($first->title, 0, 255),
            'description' => '<p>'.htmlspecialchars($first->description, \ENT_QUOTES).'</p>',
            'category_id' => (string) $leaf,
            'main_images' => array_map(static fn (string $u): array => ['uri' => $u], $uris),
            'save_mode' => $counted ? 'LISTING' : 'AS_DRAFT',
            'package_weight' => ['value' => number_format($this->weightGrams / 1000, 3, '.', ''), 'unit' => 'KILOGRAM'],
            'package_dimensions' => ['length' => (string) $this->lengthCm, 'width' => (string) $this->widthCm, 'height' => (string) $this->heightCm, 'unit' => 'CENTIMETER'],
            'skus' => $skus,
        ];
        $known = $group[0]->knownId;
        $data = $known !== null && $known !== ''
            ? $this->call('PUT', "/product/202309/products/{$known}", $token, $cipher, $body)
            : $this->call('POST', '/product/202309/products', $token, $cipher, $body);

        return (string) ($data['product_id'] ?? $known ?? '');
    }
}
