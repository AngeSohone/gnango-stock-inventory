<?php

declare(strict_types=1);

namespace Gnango\Marketing\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Tests\TestDatabases;
use Gnango\Marketing\Application\ConnectPage;
use Gnango\Marketing\Application\CreatePost;
use Gnango\Marketing\Application\ListPosts;
use Gnango\Marketing\Application\OnShopCreated;
use Gnango\Marketing\Application\PublishDuePosts;
use Gnango\Marketing\Domain\ChannelNotLinked;
use Gnango\Marketing\Domain\Network;
use Gnango\Marketing\Domain\PostStatus;
use Gnango\Marketing\Infrastructure\DbalPostRepository;
use Gnango\Marketing\Infrastructure\DbalProfileRepository;
use Gnango\Marketing\Infrastructure\FakePageClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class MarketingPostgresTest extends TestCase
{
    private const SHOP_A = '0192e3a0-0000-7000-8000-0000000000a1';
    private const SHOP_B = '0192e3a0-0000-7000-8000-0000000000a2';

    private static string $url = '';
    private Connection $connection;
    private DbalUnitOfWork $uow;
    private DbalPostRepository $posts;
    private DbalProfileRepository $profiles;
    private FixedClock $clock;
    private FakePageClient $client;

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
        $this->connection->executeStatement('TRUNCATE social_posts, shop_profiles, outbox, inbox');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->uow = new DbalUnitOfWork($this->connection);
        $this->posts = new DbalPostRepository($this->connection);
        $this->profiles = new DbalProfileRepository($this->connection);
        $this->client = new FakePageClient();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function owner(string $shop): Actor
    {
        return new Actor('0192e3a0-0000-7000-8000-000000000001', $shop, Role::OWNER);
    }

    private function shop(string $shop, bool $instagram = true): void
    {
        $this->uow->transactional($shop, fn () => (new OnShopCreated($this->profiles))(['data' => ['shop_id' => $shop, 'name' => 'Boutique', 'currency' => 'XOF']]));
        (new ConnectPage($this->profiles, $this->uow))($this->owner($shop), '1234567890', 'Ma Page', $instagram ? '9876543210' : null, null);
    }

    private function post(string $shop, string $text = 'Bonjour', bool $now = true): string
    {
        return (new CreatePost($this->posts, $this->profiles, $this->clock, $this->uow))($this->owner($shop), $text, [Network::FACEBOOK], null, $now)->id;
    }

    private function job(): PublishDuePosts
    {
        return new PublishDuePosts($this->posts, $this->profiles, $this->client, new OutboxEventBus($this->connection, $this->clock, 'marketing'), $this->clock, $this->uow);
    }

    public function testAPostRoundTripsAndIsPublishedByTheJobWithItsEventInTheOutbox(): void
    {
        $this->shop(self::SHOP_A);
        $id = $this->post(self::SHOP_A, 'Arrivage');
        self::assertSame(1, $this->job()());
        self::assertSame(0, $this->job()(), 'once only');

        $post = (new ListPosts($this->posts, $this->uow))->one($this->owner(self::SHOP_A), $id);
        self::assertSame([PostStatus::PUBLISHED, 2, 'facebook_1'], [$post->status(), $post->version(), $post->results()[0]->postId]);
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        $envelope = json_decode((string) $this->connection->fetchOne("SELECT envelope FROM outbox WHERE routing_key = 'marketing.social.post.published.v1'"), true);
        self::assertSame([self::SHOP_A, $id], [$envelope['shopid'], $envelope['subject']]);
    }

    public function testTheJobFindsDuePostsOfEveryShopButOnlyPublishesThemOnTheirOwnAccounts(): void
    {
        $this->shop(self::SHOP_A);
        $this->shop(self::SHOP_B);
        $this->post(self::SHOP_A);
        $this->post(self::SHOP_B);
        self::assertSame(2, $this->job()());
        self::assertEqualsCanonicalizing([self::SHOP_A, self::SHOP_B], array_column($this->client->sent, 'shop'));
    }

    public function testRowLevelSecurityHidesOtherShopsPosts(): void
    {
        $this->shop(self::SHOP_A);
        $this->shop(self::SHOP_B);
        $this->post(self::SHOP_A);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM social_posts'), 'no scope: nothing visible');
        self::assertSame([], (new ListPosts($this->posts, $this->uow))($this->owner(self::SHOP_B)));
        self::assertCount(1, (new ListPosts($this->posts, $this->uow))($this->owner(self::SHOP_A)));
    }

    public function testAPostForAnUnlinkedNetworkIsRefusedAndNothingIsSaved(): void
    {
        $this->shop(self::SHOP_A, instagram: false);
        try {
            (new CreatePost($this->posts, $this->profiles, $this->clock, $this->uow))($this->owner(self::SHOP_A), 'x', [Network::INSTAGRAM]);
            self::fail('expected ChannelNotLinked');
        } catch (ChannelNotLinked) {
        }
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM social_posts'));
    }

    public function testAFutureOrDraftPostIsLeftAlone(): void
    {
        $this->shop(self::SHOP_A);
        $create = new CreatePost($this->posts, $this->profiles, $this->clock, $this->uow);
        $create($this->owner(self::SHOP_A), 'draft', [Network::FACEBOOK]);
        $create($this->owner(self::SHOP_A), 'later', [Network::FACEBOOK], $this->clock->now()->modify('+1 day'));
        self::assertSame(0, $this->job()());
        self::assertSame([], $this->client->sent);
    }

    public function testTheShopHandlerIsIdempotentAndKeepsTheConnectedPage(): void
    {
        $this->shop(self::SHOP_A);
        $this->uow->transactional(self::SHOP_A, fn () => (new OnShopCreated($this->profiles))(['data' => ['shop_id' => self::SHOP_A, 'name' => 'Renamed', 'currency' => 'EUR']]));
        $page = $this->uow->transactional(self::SHOP_A, fn () => $this->profiles->page(self::SHOP_A));
        self::assertSame('1234567890', $page['page_id'] ?? null);
    }
}
