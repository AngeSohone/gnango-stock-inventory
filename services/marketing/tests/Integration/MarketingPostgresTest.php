<?php

declare(strict_types=1);

namespace Gnango\Marketing\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Identity;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Tests\TestDatabases;
use Gnango\Marketing\Application\Campaigns;
use Gnango\Marketing\Application\Channels;
use Gnango\Marketing\Application\Items;
use Gnango\Marketing\Application\OnProductChanged;
use Gnango\Marketing\Application\OnShopChanged;
use Gnango\Marketing\Application\OnSupplyReceived;
use Gnango\Marketing\Application\PublishDuePosts;
use Gnango\Marketing\Application\Publishers;
use Gnango\Marketing\Application\RenewMetaTokens;
use Gnango\Marketing\Application\RenewTikTokTokens;
use Gnango\Marketing\Application\Settings;
use Gnango\Marketing\Application\SocialLogins;
use Gnango\Marketing\Application\SocialSpace;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\PostStatus;
use Gnango\Marketing\Domain\SocialPost;
use Gnango\Marketing\Infrastructure\DbalCampaignRepository;
use Gnango\Marketing\Infrastructure\DbalProductRepository;
use Gnango\Marketing\Infrastructure\DbalShopRepository;
use Gnango\Marketing\Infrastructure\DbalSocialPostRepository;
use Gnango\Marketing\Infrastructure\HmacSigner;
use Gnango\Marketing\Infrastructure\SandboxPageClient;
use Gnango\Marketing\Infrastructure\SandboxPublisher;
use Gnango\Marketing\Infrastructure\SandboxSocialLogin;
use Gnango\Marketing\Infrastructure\SodiumSealer;
use Gnango\Marketing\Infrastructure\SodiumSecretBox;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class MarketingPostgresTest extends TestCase
{
    private const SHOP_A = '0192e3a0-0000-7000-8000-0000000000a1';
    private const SHOP_B = '0192e3a0-0000-7000-8000-0000000000a2';
    private const PRODUCT = '0192e3a0-0000-7000-8000-0000000000d1';
    private const VARIANT = '0192e3a0-0000-7000-8000-0000000000b1';
    private const SUPPLY = '0192e3a0-0000-7000-8000-0000000000c1';
    private const USER = '0192e3a0-0000-7000-8000-000000000001';

    private static string $url = '';
    private Connection $connection;
    private FixedClock $clock;
    private DbalUnitOfWork $uow;
    private DbalShopRepository $shops;
    private DbalProductRepository $products;
    private DbalCampaignRepository $campaigns;
    private DbalSocialPostRepository $posts;
    private SodiumSecretBox $secrets;
    private OutboxEventBus $events;
    private Items $items;
    private OnSupplyReceived $received;
    private Channels $channels;
    private Campaigns $campaignCases;
    private SocialSpace $space;
    private SandboxPublisher $publisher;
    private SandboxPageClient $pages;
    private SocialLogins $logins;

    public static function setUpBeforeClass(): void
    {
        if (TestDatabases::url() === null) {
            self::markTestSkipped('TEST_DATABASE_URL is not set');
        }
        self::$url = TestDatabases::create('marketing_test', dirname(__DIR__, 2).'/migrations');
    }

    public static function tearDownAfterClass(): void
    {
        TestDatabases::dropAll();
    }

    protected function setUp(): void
    {
        $this->connection = ConnectionFactory::create(self::$url);
        $this->connection->executeStatement('TRUNCATE campaigns, variant_refs, product_refs, social_posts, shop_profiles, outbox, inbox CASCADE');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->uow = new DbalUnitOfWork($this->connection);
        $this->shops = new DbalShopRepository($this->connection);
        $this->products = new DbalProductRepository($this->connection);
        $this->campaigns = new DbalCampaignRepository($this->connection);
        $this->posts = new DbalSocialPostRepository($this->connection);
        $this->secrets = new SodiumSecretBox([SodiumSecretBox::DEV_KEY]);
        $this->events = new OutboxEventBus($this->connection, $this->clock, 'marketing');
        $this->items = new Items($this->products, $this->shops);
        $this->received = new OnSupplyReceived($this->campaigns, $this->shops, $this->items, $this->clock, $this->events);
        $this->channels = new Channels($this->uow, $this->shops, $this->secrets);
        $this->publisher = new SandboxPublisher();
        $this->pages = new SandboxPageClient($this->clock);
        $this->logins = new SocialLogins(['meta' => new SandboxSocialLogin('meta'), 'tiktok' => new SandboxSocialLogin('tiktok')]);
        $settings = new Settings('https://shop.example', 'https://app.example', 'v21.0', '', '', '', '', '', '');
        $this->campaignCases = new Campaigns($this->uow, $this->campaigns, $this->products, $this->shops, $this->items, $this->received, new Publishers(['facebook' => $this->publisher, 'tiktok' => $this->publisher]), $settings, $this->events, $this->clock);
        $this->space = new SocialSpace($this->uow, $this->shops, $this->posts, $this->secrets, new SodiumSealer('key', $this->clock), new HmacSigner('key', $this->clock), $this->pages, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function owner(string $shop): Actor
    {
        return new Actor(self::USER, $shop, Role::OWNER);
    }

    private function know(string $shop): void
    {
        $this->uow->transactional($shop, function () use ($shop): void {
            (new OnShopChanged($this->shops))(['type' => 'account.shop.created.v1', 'data' => ['shop_id' => $shop, 'name' => 'Boutique', 'currency' => 'XOF']]);
            (new OnShopChanged($this->shops))(['type' => 'account.subscription.changed.v1', 'data' => ['shop_id' => $shop, 'features' => ['social.facebook', 'social.tiktok']]]);
            (new OnProductChanged($this->products))(['type' => 'catalog.product.created.v1', 'subject' => self::PRODUCT, 'aggregateversion' => 3, 'data' => [
                'product_id' => self::PRODUCT, 'shop_id' => $shop, 'name' => 'Pagne wax', 'brand' => 'Awa', 'images' => ['https://cdn.example/a.jpg'],
                'variants' => [['variant_id' => self::VARIANT, 'sku' => 'WAX-1', 'attributes' => ['Bleu'], 'prices' => [['amount' => 15000, 'currency' => 'XOF']]]],
            ]]);
        });
    }

    private function raw(string $sql): mixed
    {
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        try {
            return $this->connection->fetchOne($sql);
        } finally {
            $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'off', false)");
        }
    }

    public function testTheProjectionKeepsProductsVariantsAndPrices(): void
    {
        $this->know(self::SHOP_A);
        $product = $this->uow->transactional(self::SHOP_A, fn () => $this->products->byVariant(self::SHOP_A, self::VARIANT));
        self::assertSame(['Pagne wax Bleu', 3, ['https://cdn.example/a.jpg']], [$product?->title(self::VARIANT), $product?->version, $product?->images]);
        self::assertEquals([Money::of(15000, 'XOF')], $product?->variants[self::VARIANT]->prices);
        $shop = $this->uow->transactional(self::SHOP_A, fn () => $this->shops->get(self::SHOP_A));
        self::assertSame(['Boutique', 'XOF', ['social.facebook', 'social.tiktok']], [$shop?->name, $shop?->currency, $shop?->features]);
    }

    public function testACampaignIsDraftedOncePerSupplyPublishedAndVersioned(): void
    {
        $this->know(self::SHOP_A);
        $line = [[self::VARIANT, 'Pagne', 6]];
        $this->uow->transactional(self::SHOP_A, fn () => $this->received->draft(self::SHOP_A, self::SUPPLY, $line));
        $this->uow->transactional(self::SHOP_A, fn () => $this->received->draft(self::SHOP_A, self::SUPPLY, $line));
        self::assertSame(1, (int) $this->raw('SELECT count(*) FROM campaigns'));
        $campaign = $this->uow->transactional(self::SHOP_A, fn () => $this->campaigns->forSupply(self::SHOP_A, self::SUPPLY));
        self::assertSame([12, 2], [$campaign?->items[0]->quantity, $campaign?->version()], 'the second reception added up and moved the version');

        $this->channels->link(new Identity(self::USER, null, null, true, true), self::SHOP_A, '1234567890', null, null);
        $published = $this->campaignCases->publish($this->owner(self::SHOP_A), (string) $campaign?->id, [Channel::FACEBOOK], 2);
        self::assertSame(3, $published->version());
        self::assertSame(['drafted', 'published'], array_map(static fn (string $k): string => explode('.', $k)[2], $this->connection->fetchFirstColumn("SELECT routing_key FROM outbox WHERE routing_key LIKE 'marketing.campaign.%' ORDER BY created_at, id")));
        $stored = $this->uow->transactional(self::SHOP_A, fn () => $this->campaigns->get(self::SHOP_A, $published->id));
        self::assertSame(['published', 1, 'facebook'], [$stored?->status()->value, count($stored?->publications() ?? []), $stored?->publications()[0]->channel->value]);

        $stale = $this->uow->transactional(self::SHOP_A, fn () => $this->campaigns->get(self::SHOP_A, $published->id));
        $this->uow->transactional(self::SHOP_A, fn () => $this->campaigns->save($stale));
        $this->expectException(VersionConflict::class);
        $this->uow->transactional(self::SHOP_A, fn () => $this->campaigns->save($published));
    }

    public function testRowLevelSecurityKeepsShopsApartOnEveryTable(): void
    {
        $this->know(self::SHOP_A);
        $this->uow->transactional(self::SHOP_A, function (): void {
            $this->received->draft(self::SHOP_A, self::SUPPLY, [[self::VARIANT, 'Pagne', 6]]);
            $this->posts->add(SocialPost::compose(self::SHOP_A, 'Bonjour', [], ['facebook'], $this->clock->now(), self::USER));
        });
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM campaigns'), 'no scope: nothing visible');
        foreach (['campaigns', 'product_refs', 'variant_refs', 'shop_profiles', 'social_posts'] as $table) {
            self::assertSame(1, (int) $this->raw("SELECT count(*) FROM {$table}"), $table);
            $visible = $this->uow->transactional(self::SHOP_B, fn (): int => (int) $this->connection->fetchOne("SELECT count(*) FROM {$table}"));
            self::assertSame(0, $visible, "{$table} is invisible to another shop");
        }
        self::assertNull($this->uow->transactional(self::SHOP_B, fn () => $this->campaigns->forSupply(self::SHOP_A, self::SUPPLY)));
    }

    public function testACatalogueBelongsToOneShopEvenWhenTwoClaimItAtOnce(): void
    {
        $this->know(self::SHOP_A);
        $admin = new Identity(self::USER, null, null, true, true);
        $this->channels->link($admin, self::SHOP_A, '1234567890', null, 'tt-shop-1');
        try {
            $this->channels->link($admin, self::SHOP_B, '1234567890', null, null);
            self::fail('already linked');
        } catch (AlreadyExists $e) {
            self::assertSame('SOCIAL_ACCOUNT_TAKEN', $e->code());
        }
        // the race: both passed the check, the unique index decides
        try {
            $this->uow->transactional(self::SHOP_B, function (): void {
                $shop = $this->shops->lock(self::SHOP_B);
                $shop->link('1234567890', null, null);
                $this->shops->save($shop);
            });
            self::fail('the unique index refuses a second claim');
        } catch (AlreadyExists $e) {
            self::assertSame('SOCIAL_ACCOUNT_TAKEN', $e->code());
        }
        self::assertSame(0, (int) $this->raw("SELECT count(*) FROM shop_profiles WHERE shop_id = '".self::SHOP_B."'"), 'the failed claim left nothing behind');
        $this->channels->link($admin, self::SHOP_A, '1234567890', null, null); // the same shop may save its own ids again
    }

    public function testOwnersTokensAreRenewedBeforeTheyEndAndNotAfter(): void
    {
        $soon = '0192e3a0-0000-7000-8000-0000000000e1';
        $later = '0192e3a0-0000-7000-8000-0000000000e2';
        $gone = '0192e3a0-0000-7000-8000-0000000000e3';
        foreach ([[$soon, '+5 days'], [$later, '+40 days'], [$gone, '-1 day']] as [$shopId, $ends]) {
            $this->uow->transactional($shopId, function () use ($shopId, $ends): void {
                $shop = $this->shops->lock($shopId);
                $shop->attach(Channel::FACEBOOK, (string) random_int(1000000, 9999999));
                $shop->setMetaToken($this->secrets->seal('old-token'), '…oken', $this->clock->now()->modify($ends));
                $this->shops->save($shop);
            });
        }
        $renew = new RenewMetaTokens($this->uow, $this->shops, $this->secrets, $this->logins, $this->clock);
        self::assertSame(1, $renew(), 'only the token ending within ten days, and still valid');
        $read = fn (string $id): ?\Gnango\Marketing\Domain\ShopProfile => $this->uow->transactional($id, fn () => $this->shops->get($id));
        self::assertSame('sandbox-long-lived-token-0000', $this->secrets->open((string) $read($soon)?->metaTokenSealed));
        self::assertEquals($this->clock->now()->modify('+60 days'), $read($soon)?->metaTokenExpiresAt);
        self::assertSame('old-token', $this->secrets->open((string) $read($later)?->metaTokenSealed));
        self::assertSame('old-token', $this->secrets->open((string) $read($gone)?->metaTokenSealed), 'an expired one is not renewed: the owner reconnects');
        self::assertSame(0, $renew(), 'the renewed token now ends in 60 days');
    }

    public function testTikTokTokensAreOnlyRefreshedByTheirOwnJob(): void
    {
        $this->uow->transactional(self::SHOP_A, function (): void {
            $shop = $this->shops->lock(self::SHOP_A);
            $shop->attach(Channel::TIKTOK, 'tt-1');
            $shop->setTiktokToken($this->secrets->seal('bundle'), $this->clock->now()->modify('+1 day'));
            $this->shops->save($shop);
        });
        $job = new RenewTikTokTokens($this->uow, $this->shops, $this->secrets, $this->logins, $this->clock);
        self::assertSame(0, $job(), 'the sandbox keeps no TikTok token: nothing to refresh, nothing broken');
        self::assertSame(1, count($this->uow->system(fn () => $this->shops->expiringTiktokTokens($this->clock->now()->modify('+2 days')))));
        self::assertSame(0, count($this->uow->system(fn () => $this->shops->expiringTiktokTokens($this->clock->now()))));
    }

    public function testScheduledPostsGoOutWhenTheirTimeComesAndOnlyOnce(): void
    {
        $this->know(self::SHOP_A);
        $owner = $this->owner(self::SHOP_A);
        $this->uow->transactional(self::SHOP_A, function (): void {
            $shop = $this->shops->lock(self::SHOP_A);
            $shop->connectPage('page-1', 'Awa', $this->secrets->seal('page-token'), 'ig-1', 'awa');
            $this->shops->save($shop);
        });
        $later = $this->space->compose($owner, 'Dans une heure', [], ['facebook'], scheduledAt: $this->clock->now()->modify('+1 hour'));
        $draft = $this->space->compose($owner, 'Brouillon', [], ['facebook']);
        $job = new PublishDuePosts($this->space);
        self::assertSame(0, $job());

        $this->clock->advance('+2 hours');
        self::assertSame(1, $job());
        self::assertSame(0, $job(), 'a sent post is not sent twice');
        $posts = $this->space->list($owner);
        $byId = array_column(array_map(static fn (SocialPost $p): array => [$p->id, $p], $posts), 1, 0);
        self::assertSame([PostStatus::PUBLISHED, PostStatus::DRAFT], [$byId[$later->id]->status(), $byId[$draft->id]->status()]);
        self::assertSame(1, count($this->pages->published));
        self::assertSame(2, $byId[$later->id]->version(), 'sending saved the post once');
    }

    public function testPostsRefuseAStaleSave(): void
    {
        $this->know(self::SHOP_A);
        $post = $this->space->compose($this->owner(self::SHOP_A), 'Bonjour', [], ['facebook']);
        $first = $this->uow->transactional(self::SHOP_A, fn () => $this->posts->get(self::SHOP_A, $post->id));
        $second = $this->uow->transactional(self::SHOP_A, fn () => $this->posts->get(self::SHOP_A, $post->id));
        $this->uow->transactional(self::SHOP_A, fn () => $this->posts->save($first));
        $this->expectException(VersionConflict::class);
        $this->uow->transactional(self::SHOP_A, fn () => $this->posts->save($second));
    }
}
