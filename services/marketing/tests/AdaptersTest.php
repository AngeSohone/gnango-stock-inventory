<?php

declare(strict_types=1);

namespace Gnango\Marketing\Tests;

use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Money\Money;
use Gnango\Marketing\Application\ChannelUnavailable;
use Gnango\Marketing\Application\Post;
use Gnango\Marketing\Application\SecretBox;
use Gnango\Marketing\Application\SocialLogin;
use Gnango\Marketing\Application\SocialLoginFailed;
use Gnango\Marketing\Domain\CampaignItem;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\ShopProfile;
use Gnango\Marketing\Domain\SocialPost;
use Gnango\Marketing\Infrastructure\MetaCatalogPublisher;
use Gnango\Marketing\Infrastructure\MetaLogin;
use Gnango\Marketing\Infrastructure\MetaPageClient;
use Gnango\Marketing\Infrastructure\MetaPagesLogin;
use Gnango\Marketing\Infrastructure\SodiumSecretBox;
use Gnango\Marketing\Infrastructure\TikTokPublisher;
use Gnango\Marketing\Infrastructure\TikTokShopLogin;
use Gnango\Marketing\Infrastructure\TikTokSigner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The real network adapters, against simulated servers: what leaves, and how every answer is understood. */
final class AdaptersTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const V1 = '0192e3a0-0000-7000-8000-0000000000b1';
    private const V2 = '0192e3a0-0000-7000-8000-0000000000b2';

    private FixedClock $clock;
    private SecretBox $secrets;

    protected function setUp(): void
    {
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->secrets = new SodiumSecretBox([SodiumSecretBox::DEV_KEY]);
    }

    /** @param array<mixed> $body */
    private static function json(array $body, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type: application/json']]);
    }

    private function post(string $variant = self::V1, ?int $quantity = 5, ?string $known = null, string $product = 'p1'): Post
    {
        $item = new CampaignItem($variant, $product, 'Pagne wax Bleu', $quantity, 'WAX-1', 'Un beau pagne', 'Awa', Money::of(15000, 'XOF'), 'https://cdn.example/a.jpg', ['https://cdn.example/a.jpg', 'https://cdn.example/b.jpg']);

        return new Post($item, 'https://shop.example/p/1', $known);
    }

    private function shopWithMeta(?\DateTimeImmutable $expires = null): ShopProfile
    {
        $shop = new ShopProfile(self::SHOP);
        $shop->setMetaToken($this->secrets->seal('EAAB-owner-token'), '…oken', $expires ?? $this->clock->now()->modify('+30 days'));

        return $shop;
    }

    public function testTheMetaCatalogueGetsEveryItemWithItsPaymentLink(): void
    {
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen) {
            $seen[] = [$method, $url, $options['body']];

            return self::json(['handles' => ['h1']]);
        });
        $result = (new MetaCatalogPublisher($this->secrets, $http, $this->clock))->publish(Channel::FACEBOOK, '1234567890', $this->shopWithMeta(), [$this->post(), $this->post(self::V2, null)]);

        self::assertSame(['POST', 'https://graph.facebook.com/v21.0/1234567890/items_batch'], [$seen[0][0], $seen[0][1]]);
        parse_str($seen[0][2], $form);
        self::assertSame(['EAAB-owner-token', 'PRODUCT_ITEM', 'true'], [$form['access_token'], $form['item_type'], $form['allow_upsert']]);
        $items = json_decode($form['requests'], true);
        self::assertSame('UPDATE', $items[0]['method']);
        self::assertEquals([
            'id' => 'WAX-1', 'title' => 'Pagne wax Bleu', 'description' => 'Un beau pagne', 'availability' => 'in stock', 'condition' => 'new', 'price' => '15000 XOF',
            'link' => 'https://shop.example/p/1', 'image_link' => 'https://cdn.example/a.jpg', 'additional_image_link' => ['https://cdn.example/b.jpg'],
            'quantity_to_sell_on_facebook' => 5, 'brand' => 'Awa',
        ], $items[0]['data']);
        self::assertArrayNotHasKey('quantity_to_sell_on_facebook', $items[1]['data'], 'a product post leaves the stock to Meta');
        self::assertSame([self::V1 => 'WAX-1', self::V2 => 'WAX-1'], $result->published);
    }

    public function testAMetaRefusalIsReportedPerItemAndAnUnusableTokenStopsEverything(): void
    {
        $refuse = new MockHttpClient(self::json(['error' => ['message' => 'Invalid catalogue', 'code' => 100]], 400));
        $result = (new MetaCatalogPublisher($this->secrets, $refuse, $this->clock))->publish(Channel::WHATSAPP, '1', $this->shopWithMeta(), [$this->post()]);
        self::assertSame([[], [self::V1 => 'Invalid catalogue']], [$result->published, $result->failed]);

        $publisher = new MetaCatalogPublisher($this->secrets, new MockHttpClient(self::json([])), $this->clock);
        foreach ([[new ShopProfile(self::SHOP), 'no Meta connection'], [$this->shopWithMeta($this->clock->now()->modify('-1 day')), 'expired']] as [$shop, $why]) {
            try {
                $publisher->publish(Channel::FACEBOOK, '1', $shop, [$this->post()]);
                self::fail('refused');
            } catch (ChannelUnavailable $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
        $this->expectException(ChannelUnavailable::class);
        $publisher->publish(Channel::TIKTOK, '1', $this->shopWithMeta(), [$this->post()]);
    }

    public function testAWholeCatalogueGoesInBatches(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls) {
            ++$calls;

            return self::json([]);
        });
        $posts = [];
        for ($n = 0; $n < 2001; ++$n) {
            $posts[] = $this->post(sprintf('0192e3a0-0000-7000-8000-%012d', $n));
        }
        $result = (new MetaCatalogPublisher($this->secrets, $http, $this->clock))->publish(Channel::FACEBOOK, '1', $this->shopWithMeta(), $posts);
        self::assertSame([3, 2001], [$calls, count($result->published)]);
    }

    public function testMetaUnreachableIsAChannelProblemNotACrash(): void
    {
        $http = new MockHttpClient(static fn () => new MockResponse('', ['error' => 'connection refused']));
        $this->expectException(ChannelUnavailable::class);
        (new MetaCatalogPublisher($this->secrets, $http, $this->clock))->publish(Channel::FACEBOOK, '1', $this->shopWithMeta(), [$this->post()]);
    }

    public function testMetaSignInListsTheCataloguesOfTheBusinessesAndExchangesTokens(): void
    {
        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$urls) {
            $urls[] = $url;
            $path = (string) parse_url($url, PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/oauth/access_token') && str_contains($url, 'fb_exchange_token') => self::json(['access_token' => 'long-token', 'expires_in' => 5184000]),
                str_ends_with($path, '/oauth/access_token') => self::json(['access_token' => 'short-token']),
                str_ends_with($path, '/me/businesses') => self::json(['data' => [['id' => 'b1', 'name' => 'Awa Wax']]]),
                str_ends_with($path, '/b1/owned_product_catalogs') => self::json(['data' => [['id' => '111', 'name' => 'Catalogue A'], ['id' => '222']]]),
                str_ends_with($path, '/b1/client_product_catalogs') => self::json(['data' => [['id' => '111', 'name' => 'Duplicate']]]),
                str_ends_with($path, '/agencies') => self::json(['success' => true]),
                default => self::json([], 404),
            };
        });
        $login = new MetaLogin($http, 'app-1', 'secret-1', 'v21.0', 'biz-1');

        parse_str((string) parse_url($login->authorizeUrl('the-state', 'https://app.example/connect/callback'), PHP_URL_QUERY), $query);
        self::assertSame(['app-1', 'the-state', 'code', 'catalog_management,business_management', 'https://app.example/connect/callback'], [$query['client_id'], $query['state'], $query['response_type'], $query['scope'], $query['redirect_uri']]);

        $session = $login->accounts('the-code', 'https://app.example/connect/callback');
        self::assertSame('short-token', $session->grant);
        self::assertSame([['111', 'Catalogue A', 'Business: Awa Wax', ['facebook', 'whatsapp']], ['222', '222', 'Business: Awa Wax', ['facebook', 'whatsapp']]], array_map(static fn ($o): array => [$o->id, $o->name, $o->detail, $o->channels], $session->options));

        $long = $login->longLivedToken('short-token', $this->clock->now());
        self::assertSame(['long-token', $this->clock->now()->modify('+5184000 seconds')->format(DATE_ATOM)], [$long?->token, $long?->expiresAt->format(DATE_ATOM)]);
        self::assertSame(SocialLogin::SHARED, $login->share('short-token', '111'));
        self::assertSame(SocialLogin::SHARE_MANUAL, (new MetaLogin($http, 'a', 's', 'v21.0'))->share('short-token', '111'), 'no business of ours to share with');
    }

    public function testMetaSignInFailuresAreHandled(): void
    {
        $refusing = new MockHttpClient(static fn () => self::json(['error' => ['message' => 'Code expired']], 400));
        $login = new MetaLogin($refusing, 'a', 's', 'v21.0', 'biz');
        self::assertNull($login->longLivedToken('x', $this->clock->now()));
        self::assertNull($login->longLivedToken('', $this->clock->now()));
        self::assertSame(SocialLogin::SHARE_MANUAL, $login->share('x', '1'));
        try {
            $login->accounts('c', 'https://app.example/cb');
            self::fail('refused');
        } catch (SocialLoginFailed $e) {
            self::assertSame('Code expired', $e->getMessage());
        }
        $down = new MetaLogin(new MockHttpClient(static fn () => new MockResponse('', ['error' => 'down'])), 'a', 's', 'v21.0', 'biz');
        self::assertSame(SocialLogin::SHARE_MANUAL, $down->share('x', '1'));
        $this->expectException(SocialLoginFailed::class);
        $down->accounts('c', 'https://app.example/cb');
    }

    public function testThePagesSignInReadsEachPageWithItsOwnToken(): void
    {
        $http = new MockHttpClient(function (string $method, string $url) {
            $path = (string) parse_url($url, PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/oauth/access_token') && str_contains($url, 'fb_exchange_token') => self::json(['access_token' => 'long-user']),
                str_ends_with($path, '/oauth/access_token') => self::json(['access_token' => 'short-user']),
                str_ends_with($path, '/me/accounts') => self::json(['data' => [
                    ['id' => 'p1', 'name' => 'Awa Wax', 'access_token' => 'page-token-1', 'instagram_business_account' => ['id' => 'ig1', 'username' => 'awa_wax']],
                    ['id' => 'p2', 'name' => 'Sans jeton'],
                    ['id' => 'p3', 'access_token' => 'page-token-3'],
                ]]),
                default => self::json([], 404),
            };
        });
        $login = new MetaPagesLogin($http, 'app-1', 'secret-1', 'v21.0');
        self::assertStringContainsString('pages_manage_posts', $login->authorizeUrl('s', 'https://app.example/cb'));
        $session = $login->accounts('c', 'https://app.example/cb');
        self::assertSame([['p1', 'Instagram @awa_wax'], ['p3', 'Facebook uniquement']], array_map(static fn ($o): array => [$o->id, $o->detail], $session->options));
        $pages = json_decode($session->grant, true);
        self::assertSame(['t' => 'page-token-1', 'n' => 'Awa Wax', 'ig' => 'ig1', 'in' => 'awa_wax'], $pages['p1']);
        self::assertNull($login->longLivedToken('x', $this->clock->now()));
        self::assertSame(SocialLogin::SHARE_NOT_NEEDED, $login->share('x', 'p1'));
    }

    private function pageShop(): ShopProfile
    {
        $shop = new ShopProfile(self::SHOP);
        $shop->connectPage('page-1', 'Awa', 'sealed', 'ig-1', 'awa_wax');

        return $shop;
    }

    /** @param list<string> $images @param list<string> $networks */
    private function socialPost(array $images, array $networks, ?string $link = null): SocialPost
    {
        return SocialPost::compose(self::SHOP, 'Arrivage', $images, $networks, $this->clock->now(), 'u1', $link);
    }

    public function testAFacebookTextPostGoesToTheFeedAndAPhotoToThePhotos(): void
    {
        $calls = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls) {
            $calls[] = [$method, (string) parse_url($url, PHP_URL_PATH), $options['body'] ?? null];

            return self::json(['id' => 'page-1_999']);
        });
        $client = new MetaPageClient($http, $this->clock);
        $results = $client->publish($this->pageShop(), 'page-token', $this->socialPost([], ['facebook'], 'https://shop.example/p/1'));
        self::assertSame('/v21.0/page-1/feed', $calls[0][1]);
        parse_str($calls[0][2], $form);
        self::assertSame(['Arrivage', 'https://shop.example/p/1', 'page-token'], [$form['message'], $form['link'], $form['access_token']]);
        self::assertSame(['facebook', 'page-1_999', 'https://www.facebook.com/page-1_999'], [$results[0]->network, $results[0]->postId, $results[0]->url]);

        $client->publish($this->pageShop(), 'page-token', $this->socialPost(['https://cdn.example/a.jpg'], ['facebook']));
        self::assertSame('/v21.0/page-1/photos', $calls[1][1]);
    }

    public function testSeveralPhotosAreUploadedUnpublishedThenAttachedToOneFeedPost(): void
    {
        $calls = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls) {
            $calls[] = [(string) parse_url($url, PHP_URL_PATH), $options['body'] ?? ''];

            return self::json(['id' => 'photo-'.count($calls)]);
        });
        (new MetaPageClient($http, $this->clock))->publish($this->pageShop(), 't', $this->socialPost(['https://cdn.example/a.jpg', 'https://cdn.example/b.jpg'], ['facebook']));
        self::assertSame(['/v21.0/page-1/photos', '/v21.0/page-1/photos', '/v21.0/page-1/feed'], array_column($calls, 0));
        parse_str($calls[2][1], $form);
        self::assertSame('{"media_fbid":"photo-1"}', $form['attached_media']['0']);
        self::assertSame('{"media_fbid":"photo-2"}', $form['attached_media']['1']);
    }

    public function testInstagramCreatesAContainerThenPublishesIt(): void
    {
        $paths = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$paths) {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $paths[] = $method.' '.$path;

            return match (true) {
                str_ends_with($path, '/ig-1/media') => self::json(['id' => 'container-'.count($paths)]),
                str_ends_with($path, '/media_publish') => self::json(['id' => 'media-9']),
                str_ends_with($path, '/media-9') => self::json(['permalink' => 'https://www.instagram.com/p/abc/']),
                default => self::json([], 404),
            };
        });
        $client = new MetaPageClient($http, $this->clock);
        $result = $client->publish($this->pageShop(), 't', $this->socialPost(['https://cdn.example/a.jpg'], ['instagram']))[0];
        self::assertSame(['instagram', 'media-9', 'https://www.instagram.com/p/abc/'], [$result->network, $result->postId, $result->url]);
        self::assertSame(['POST /v21.0/ig-1/media', 'POST /v21.0/ig-1/media_publish', 'GET /v21.0/media-9'], $paths);

        $paths = [];
        $client->publish($this->pageShop(), 't', $this->socialPost(['https://cdn.example/a.jpg', 'https://cdn.example/b.jpg'], ['instagram']));
        self::assertSame(['POST /v21.0/ig-1/media', 'POST /v21.0/ig-1/media', 'POST /v21.0/ig-1/media', 'POST /v21.0/ig-1/media_publish', 'GET /v21.0/media-9'], $paths, 'a carousel: one container per photo, then the carousel');
    }

    public function testARefusedNetworkDoesNotHideTheOtherAndAnExpiredTokenIsAChannelProblem(): void
    {
        $http = new MockHttpClient(static fn (string $method, string $url) => str_contains($url, '/page-1/photos') ? self::json(['error' => ['message' => 'Duplicate status', 'code' => 506]], 400) : self::json(['id' => 'ok-1']));
        $results = (new MetaPageClient($http, $this->clock))->publish($this->pageShop(), 't', $this->socialPost(['https://cdn.example/a.jpg'], ['facebook', 'instagram']));
        self::assertSame([['facebook', null, 'Duplicate status'], ['instagram', 'ok-1', null]], array_map(static fn ($r): array => [$r->network, $r->postId, $r->error], $results));

        $revoked = new MetaPageClient(new MockHttpClient(self::json(['error' => ['message' => 'Token expired', 'code' => 190]], 400)), $this->clock);
        $this->expectException(ChannelUnavailable::class);
        $revoked->publish($this->pageShop(), 't', $this->socialPost([], ['facebook']));
    }

    public function testCommentsAreReadFromBothNetworksAndRepliesGoToTheRightEdge(): void
    {
        $calls = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls) {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $calls[] = $method.' '.$path;

            return match (true) {
                str_ends_with($path, '/page-1/published_posts') => self::json(['data' => [['id' => 'fp1', 'message' => 'Arrivage de wax', 'comments' => ['data' => [
                    ['id' => 'fc1', 'message' => 'Dispo ?', 'created_time' => '2026-12-05T09:00:00+0000', 'from' => ['id' => 'u1', 'name' => 'Awa'], 'comments' => ['data' => [['id' => 'r1', 'from' => ['id' => 'page-1']]]]],
                    ['id' => 'fc2', 'message' => '', 'created_time' => '2026-12-05T09:30:00+0000'],
                ]]]]]),
                str_ends_with($path, '/ig-1/media') => self::json(['data' => [['id' => 'im1', 'caption' => 'Photo', 'comments' => ['data' => [
                    ['id' => 'ic1', 'text' => 'Prix ?', 'username' => 'fatou', 'timestamp' => '2026-12-05T09:45:00+0000'],
                    ['id' => 'ic2', 'text' => 'Merci !', 'username' => 'AWA_WAX', 'timestamp' => '2026-12-05T09:50:00+0000'],
                ]]]]]),
                str_ends_with($path, '/comments') || str_ends_with($path, '/replies') => self::json(['id' => 'reply-1']),
                default => self::json([], 404),
            };
        });
        $client = new MetaPageClient($http, $this->clock);
        $comments = $client->comments($this->pageShop(), 't', ['facebook', 'instagram'], 10);
        self::assertSame([['ic1', 'instagram', false], ['fc1', 'facebook', true]], array_map(static fn ($c): array => [$c->id, $c->network, $c->replied], $comments), 'newest first, empty and own comments left out');
        self::assertCount(1, $client->comments($this->pageShop(), 't', ['facebook', 'instagram'], 1));

        self::assertSame('reply-1', $client->reply($this->pageShop(), 't', 'facebook', 'fc1', 'Oui !'));
        $client->reply($this->pageShop(), 't', 'instagram', 'ic1', 'Oui !');
        self::assertSame(['POST /v21.0/fc1/comments', 'POST /v21.0/ic1/replies'], array_slice($calls, -2));
    }

    // -- TikTok ----------------------------------------------------------------------------------------------

    public function testTheTikTokSignatureCoversThePathTheSortedParametersAndTheBody(): void
    {
        $expected = hash_hmac('sha256', 'sec/product/202309/productsapp_keyKEYshop_ciphercipherhtimestamp100{"a":1}sec', 'sec');
        self::assertSame($expected, TikTokSigner::sign('sec', '/product/202309/products', ['timestamp' => '100', 'sign' => 'ignored', 'shop_cipher' => 'cipherh', 'access_token' => 'ignored', 'app_key' => 'KEY'], '{"a":1}'));
        self::assertSame(TikTokSigner::sign('s', '/p', ['a' => '1', 'b' => '2']), TikTokSigner::sign('s', '/p', ['b' => '2', 'a' => '1']));
        self::assertNotSame(TikTokSigner::sign('s', '/p', ['a' => '1']), TikTokSigner::sign('s', '/p', ['a' => '1'], 'body'));
    }

    private function tiktokShop(): ShopProfile
    {
        $shop = new ShopProfile(self::SHOP);
        $shop->setTiktokToken($this->secrets->seal(json_encode(['a' => 'seller-access', 'r' => 'seller-refresh', 'ae' => $this->clock->now()->getTimestamp() + 86400 * 5, 're' => 0], JSON_THROW_ON_ERROR)), $this->clock->now()->modify('+5 days'));

        return $shop;
    }

    /** @param list<array{string, string, array<string, string>, string}> $seen */
    private function tiktokServer(array &$seen, bool $refuseCreate = false): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use (&$seen, $refuseCreate) {
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $seen[] = [$method, $path, $query, (string) ($options['body'] ?? '')];

            return match (true) {
                str_starts_with($url, 'https://cdn.example/') => new MockResponse('IMAGEBYTES', ['response_headers' => ['content-type: image/png']]),
                $path === '/authorization/202309/shops' => self::json(['code' => 0, 'data' => ['shops' => [['id' => 'other', 'cipher' => 'nope'], ['id' => 'tt-1', 'cipher' => 'the-cipher']]]]),
                $path === '/logistics/202309/warehouses' => self::json(['code' => 0, 'data' => ['warehouses' => [['id' => 'w-return', 'type' => 'RETURN_WAREHOUSE'], ['id' => 'w-sales', 'type' => 'SALES_WAREHOUSE']]]]),
                $path === '/product/202309/images/upload' => self::json(['code' => 0, 'data' => ['uri' => 'tos://img-'.count($seen)]]),
                $path === '/product/202309/categories/recommend' => self::json(['code' => 0, 'data' => ['leaf_category' => ['id' => '600001']]]),
                str_starts_with($path, '/product/202309/products') => $refuseCreate ? self::json(['code' => 12052, 'message' => 'Title too short'], 200) : self::json(['code' => 0, 'data' => ['product_id' => 'tt-product-1']]),
                default => self::json([], 404),
            };
        });
    }

    public function testTikTokGetsOneProductPerGroupWithItsVariantsAsSkus(): void
    {
        $seen = [];
        $publisher = new TikTokPublisher($this->tiktokServer($seen), $this->clock, $this->secrets, 'APPKEY', 'APPSECRET');
        $result = $publisher->publish(Channel::TIKTOK, 'tt-1', $this->tiktokShop(), [$this->post(self::V1, null), $this->post(self::V2, null)]);
        self::assertSame([self::V1 => 'tt-product-1', self::V2 => 'tt-product-1'], $result->published, 'the two variants of one product are the SKUs of one TikTok product');

        $create = array_values(array_filter($seen, static fn (array $r): bool => $r[0] === 'POST' && $r[1] === '/product/202309/products'))[0];
        $body = json_decode($create[3], true);
        self::assertSame(['AS_DRAFT', '600001'], [$body['save_mode'], $body['category_id']], 'stock unknown: a draft the owner lists');
        self::assertCount(2, $body['main_images']);
        self::assertStringStartsWith('tos://img-', $body['main_images'][0]['uri']);
        self::assertCount(2, $body['skus']);
        self::assertSame(['WAX-1', ['amount' => '15000.00', 'currency' => 'XOF'], [['warehouse_id' => 'w-sales', 'quantity' => 0]]], [$body['skus'][0]['seller_sku'], $body['skus'][0]['price'], $body['skus'][0]['inventory']], 'the sales warehouse, not the return one');
        self::assertSame('Variante', $body['skus'][0]['sales_attributes'][0]['name']);
        self::assertSame(['0.500', 'KILOGRAM'], [$body['package_weight']['value'], $body['package_weight']['unit']]);

        // every call is signed over its own path, parameters and body, with the seller's token in the header
        foreach ($seen as [$method, $path, $query, $sent]) {
            if (!isset($query['sign'])) {
                continue; // a photo download
            }
            $unsigned = $query;
            unset($unsigned['sign']);
            $isUpload = $path === '/product/202309/images/upload';
            self::assertSame(TikTokSigner::sign('APPSECRET', $path, $unsigned, $isUpload ? '' : $sent), $query['sign'], "{$method} {$path}");
            self::assertSame('APPKEY', $query['app_key']);
        }
        $shopsCall = $seen[0];
        self::assertArrayNotHasKey('shop_cipher', $shopsCall[2]);
        self::assertSame('the-cipher', $create[2]['shop_cipher']);
    }

    public function testAReceptionListsOnTikTokAndAnEarlierProductIsUpdated(): void
    {
        $seen = [];
        $publisher = new TikTokPublisher($this->tiktokServer($seen), $this->clock, $this->secrets, 'APPKEY', 'APPSECRET', weightGrams: 800, lengthCm: 30, widthCm: 20, heightCm: 5);
        $publisher->publish(Channel::TIKTOK, 'tt-1', $this->tiktokShop(), [$this->post(self::V1, 3, 'tt-old')]);
        $write = array_values(array_filter($seen, static fn (array $r): bool => $r[1] === '/product/202309/products/tt-old'))[0];
        self::assertSame('PUT', $write[0]);
        $body = json_decode($write[3], true);
        self::assertSame(['LISTING', '0.800', '30', [['warehouse_id' => 'w-sales', 'quantity' => 3]]], [$body['save_mode'], $body['package_weight']['value'], $body['package_dimensions']['length'], $body['skus'][0]['inventory']]);
        self::assertArrayNotHasKey('sales_attributes', $body['skus'][0], 'one variant, no choice to make');
    }

    public function testATikTokRefusalFailsTheProductNotTheCampaign(): void
    {
        $seen = [];
        $result = (new TikTokPublisher($this->tiktokServer($seen, refuseCreate: true), $this->clock, $this->secrets, 'k', 's'))->publish(Channel::TIKTOK, 'tt-1', $this->tiktokShop(), [$this->post(self::V1, 3)]);
        self::assertSame([[], [self::V1 => 'Title too short']], [$result->published, $result->failed]);

        $noShop = new TikTokPublisher($this->tiktokServer($seen), $this->clock, $this->secrets, 'k', 's');
        foreach ([[new ShopProfile(self::SHOP), 'no TikTok connection'], [$this->expiredTikTok(), 'expired']] as [$shop, $why]) {
            try {
                $noShop->publish(Channel::TIKTOK, 'tt-1', $shop, [$this->post()]);
                self::fail('refused');
            } catch (ChannelUnavailable $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
        try {
            $noShop->publish(Channel::TIKTOK, 'a-shop-that-was-revoked', $this->tiktokShop(), [$this->post()]);
            self::fail('refused');
        } catch (ChannelUnavailable $e) {
            self::assertStringContainsString('not authorised', $e->getMessage());
        }
        $this->expectException(ChannelUnavailable::class);
        $noShop->publish(Channel::FACEBOOK, 'x', $this->tiktokShop(), [$this->post()]);
    }

    private function expiredTikTok(): ShopProfile
    {
        $shop = new ShopProfile(self::SHOP);
        $shop->setTiktokToken($this->secrets->seal('{"a":"x"}'), $this->clock->now()->modify('-1 hour'));

        return $shop;
    }

    public function testTikTokSignInListsTheAuthorisedShopsAndKeepsTheSellersTokensAsOneBundle(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) {
            $path = (string) parse_url($url, PHP_URL_PATH);

            return match ($path) {
                '/api/v2/token/get' => self::json(['code' => 0, 'data' => ['access_token' => 'acc', 'refresh_token' => 'ref', 'access_token_expire_in' => 1796500000, 'refresh_token_expire_in' => 1799000000]]),
                '/authorization/202309/shops' => self::json(['code' => 0, 'data' => ['shops' => [['id' => 'tt-1', 'name' => 'Awa Wax', 'region' => 'CI', 'cipher' => 'c']]]]),
                default => self::json([], 404),
            };
        });
        $login = new TikTokShopLogin($http, $this->clock, 'APPKEY', 'APPSECRET', 'SERVICE');
        self::assertSame('https://services.tiktokshop.com/open/authorize?service_id=SERVICE&state=st', $login->authorizeUrl('st', 'https://ignored.example'));
        $session = $login->accounts('auth-code', 'https://ignored.example');
        self::assertSame([['tt-1', 'Awa Wax', 'TikTok Shop · CI', ['tiktok']]], array_map(static fn ($o): array => [$o->id, $o->name, $o->detail, $o->channels], $session->options));
        self::assertSame(['a' => 'acc', 'r' => 'ref', 'ae' => 1796500000, 're' => 1799000000], json_decode($session->grant, true));
        self::assertSame(SocialLogin::SHARE_NOT_NEEDED, $login->share($session->grant, 'tt-1'));
    }

    public function testTikTokTokensAreRefreshedOnlyWhenTheyAreAboutToEnd(): void
    {
        $refreshes = 0;
        $http = new MockHttpClient(function (string $method, string $url) use (&$refreshes) {
            ++$refreshes;
            self::assertStringContainsString('refresh_token=old-refresh', $url);

            return self::json(['code' => 0, 'data' => ['access_token' => 'new-acc', 'refresh_token' => 'new-ref', 'access_token_expire_in' => 1796900000, 'refresh_token_expire_in' => 1799000000]]);
        });
        $login = new TikTokShopLogin($http, $this->clock, 'k', 's', 'svc');
        $now = $this->clock->now();
        $fresh = json_encode(['a' => 'acc', 'r' => 'old-refresh', 'ae' => $now->getTimestamp() + 6 * 86400, 're' => 0], JSON_THROW_ON_ERROR);
        self::assertSame($fresh, $login->longLivedToken($fresh, $now)?->token);
        self::assertSame(0, $refreshes, 'just issued: nothing to refresh');

        $ending = json_encode(['a' => 'acc', 'r' => 'old-refresh', 'ae' => $now->getTimestamp() + 3600, 're' => 0], JSON_THROW_ON_ERROR);
        $renewed = $login->longLivedToken($ending, $now);
        self::assertSame([1, 'new-acc', 1796900000], [$refreshes, json_decode((string) $renewed?->token, true)['a'], $renewed?->expiresAt->getTimestamp()]);

        $refused = new TikTokShopLogin(new MockHttpClient(self::json(['code' => 105002, 'message' => 'refresh token expired'])), $this->clock, 'k', 's', 'svc');
        self::assertNull($refused->longLivedToken($ending, $now));
        self::assertNull($refused->longLivedToken('not json', $now));
    }
}
