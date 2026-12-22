<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Catalog\Application\OnShopCreated;
use Gnango\Catalog\Application\Products;
use Gnango\Catalog\Domain\VariantSpec;
use Gnango\Catalog\Infrastructure\DbalCategoryRepository;
use Gnango\Catalog\Infrastructure\DbalProductRepository;
use Gnango\Catalog\Infrastructure\DbalProviderRepository;
use Gnango\Catalog\Infrastructure\DbalShopSettingsRepository;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Messaging\BrokerConsumer;
use Gnango\Kernel\Messaging\BrokerPublisher;
use Gnango\Kernel\Messaging\DbalInbox;
use Gnango\Kernel\Messaging\EventPublisher;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Messaging\OutboxRelay;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Tests\TestDatabases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Outbox relay, PostgreSQL broker, consumer and inbox against a real PostgreSQL: the whole path of an event from
 * the service that produced it to the service that handles it.
 */
#[Group('integration')]
final class MessagingPostgresTest extends TestCase
{
    private const SHOP_A = '0192e3a0-0000-7000-8000-0000000000a1';
    private const SHOP_B = '0192e3a0-0000-7000-8000-0000000000a2';
    private const OWNER = '0192e3a0-0000-7000-8000-000000000001';

    private static string $catalogUrl = '';
    private static string $eventsUrl = '';
    private Connection $catalog;
    private Connection $events;
    private FixedClock $clock;

    public static function setUpBeforeClass(): void
    {
        if (TestDatabases::url() === null) {
            self::markTestSkipped('TEST_DATABASE_URL is not set');
        }
        self::$catalogUrl = TestDatabases::create('msg_catalog', dirname(__DIR__, 2).'/migrations');
        self::$eventsUrl = TestDatabases::create('msg_events');
    }

    public static function tearDownAfterClass(): void
    {
        TestDatabases::dropAll();
    }

    protected function setUp(): void
    {
        $this->catalog = ConnectionFactory::create(self::$catalogUrl);
        $this->events = ConnectionFactory::create(self::$eventsUrl);
        $this->catalog->executeStatement('TRUNCATE products, variants, categories, providers, outbox, inbox, shop_settings CASCADE');
        (new BrokerPublisher($this->events))->publish(['id' => 'warmup', 'type' => 'warmup']); // creates the broker tables
        $this->events->executeStatement('TRUNCATE broker_events, broker_subscriptions, broker_deliveries CASCADE');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
    }

    protected function tearDown(): void
    {
        $this->catalog->close();
        $this->events->close();
    }

    private function createProduct(string $shop, string $sku): string
    {
        $uow = new DbalUnitOfWork($this->catalog);
        $settings = new DbalShopSettingsRepository($this->catalog);
        $uow->transactional($shop, fn () => $settings->save($shop, 'Shop', 'XOF', null));
        $create = new Products(new DbalProductRepository($this->catalog), new DbalCategoryRepository($this->catalog), new DbalProviderRepository($this->catalog), $settings, new OutboxEventBus($this->catalog, $this->clock, 'catalog'), $this->clock, $uow);
        $owner = new Actor(self::OWNER, $shop, Role::OWNER);

        return $create->create($owner, 'Wax', [new VariantSpec([Money::of(100, 'XOF')], $sku)])->id;
    }

    private function relay(?EventPublisher $publisher = null): OutboxRelay
    {
        return new OutboxRelay($this->catalog, $publisher ?? new BrokerPublisher($this->events));
    }

    /** @param array<string, callable(array<string, mixed>): void> $handlers */
    private function consumer(string $service, array $handlers, int $maxAttempts = 4): BrokerConsumer
    {
        $consumer = new BrokerConsumer($this->events, $service, $handlers, maxAttempts: $maxAttempts, retryDelay: 0.0);
        $consumer->start();

        return $consumer;
    }

    public function testAnEventTravelsFromTheOutboxToAnotherServiceExactlyOnce(): void
    {
        $seen = [];
        $inventory = $this->consumer('inventory', ['catalog.product.created.v1' => static function (array $e) use (&$seen): void {
            $seen[] = $e['subject'];
        }]);
        $id = $this->createProduct(self::SHOP_A, 'WAX-1');

        self::assertSame(1, $this->relay()->runOnce());
        self::assertSame(0, $this->relay()->runOnce(), 'a published row is not published again');
        self::assertNotNull($this->catalog->fetchOne('SELECT published_at FROM outbox'));

        self::assertSame(1, $inventory->runOnce());
        self::assertSame(0, $inventory->runOnce());
        self::assertSame([$id], $seen);
        self::assertSame('done', $this->events->fetchOne("SELECT state FROM broker_deliveries WHERE consumer = 'inventory'"));
    }

    public function testOnlyTheSubscribersOfAnEventTypeReceiveIt(): void
    {
        $this->consumer('inventory', ['catalog.product.created.v1' => static function (): void {}]);
        $this->consumer('marketing', ['catalog.product.deleted.v1' => static function (): void {}]);
        $this->createProduct(self::SHOP_A, 'WAX-1');
        $this->relay()->runOnce();

        self::assertSame(['inventory'], $this->events->fetchFirstColumn('SELECT consumer FROM broker_deliveries'));
    }

    public function testAnEventPublishedBeforeASubscriptionIsNotDelivered(): void
    {
        $this->createProduct(self::SHOP_A, 'WAX-1');
        $this->relay()->runOnce();
        $late = $this->consumer('inventory', ['catalog.product.created.v1' => static function (): void {}]);

        self::assertSame(0, $late->runOnce());
    }

    public function testAFailingHandlerIsRetriedThenParkedAsDead(): void
    {
        $calls = 0;
        $consumer = $this->consumer('inventory', ['catalog.product.created.v1' => static function () use (&$calls): void {
            ++$calls;
            throw new \RuntimeException('boom');
        }], maxAttempts: 3);
        $this->createProduct(self::SHOP_A, 'WAX-1');
        $this->relay()->runOnce();

        for ($i = 0; $i < 5; ++$i) {
            $consumer->runOnce();
        }

        self::assertSame(3, $calls);
        $row = $this->events->fetchAssociative("SELECT state, attempts, last_error FROM broker_deliveries WHERE consumer = 'inventory'");
        self::assertSame(['dead', 3, 'boom'], [$row['state'] ?? null, (int) ($row['attempts'] ?? 0), $row['last_error'] ?? null]);
    }

    public function testWhenTheBrokerIsDownTheEventsStayInTheOutboxInOrder(): void
    {
        $this->createProduct(self::SHOP_A, 'A1');
        $this->createProduct(self::SHOP_A, 'A2');
        $down = new class implements EventPublisher {
            public function publish(array $envelope): void
            {
                throw new \RuntimeException('broker unreachable');
            }
        };

        self::assertSame(0, $this->relay($down)->runOnce());
        self::assertSame(2, (int) $this->catalog->fetchOne('SELECT count(*) FROM outbox WHERE published_at IS NULL'));
        self::assertSame(1, (int) $this->catalog->fetchOne('SELECT max(attempts) FROM outbox'));
        self::assertStringContainsString('unreachable', (string) $this->catalog->fetchOne('SELECT last_error FROM outbox WHERE attempts = 1'));

        $order = [];
        $this->consumer('inventory', ['catalog.product.created.v1' => static function () {}]);
        self::assertSame(2, $this->relay()->runOnce());
        foreach ($this->events->fetchFirstColumn('SELECT envelope->\'data\'->>\'skus\' FROM broker_events ORDER BY seq') as $skus) {
            $order[] = $skus;
        }
        self::assertSame(['["A1"]', '["A2"]'], $order);
    }

    public function testPublishingTheSameEventTwiceStoresItOnce(): void
    {
        $this->consumer('inventory', ['catalog.product.created.v1' => static function (): void {}]);
        $publisher = new BrokerPublisher($this->events);
        $envelope = ['id' => 'same-id', 'type' => 'catalog.product.created.v1', 'data' => []];
        $publisher->publish($envelope);
        $publisher->publish($envelope);

        self::assertSame(1, (int) $this->events->fetchOne('SELECT count(*) FROM broker_events'));
        self::assertSame(1, (int) $this->events->fetchOne('SELECT count(*) FROM broker_deliveries'));
    }

    public function testTheInboxHandlesARedeliveredMessageOnceAndRollsBackAFailedOne(): void
    {
        $uow = new DbalUnitOfWork($this->catalog);
        $settings = new DbalShopSettingsRepository($this->catalog);
        $registry = new HandlerRegistry(['account.shop.created.v1' => new OnShopCreated($settings)], $uow, new DbalInbox($this->catalog), 'catalog');
        $handle = $registry->callables()['account.shop.created.v1'];
        $envelope = [
            'id' => 'evt-1', 'type' => 'account.shop.created.v1', 'shopid' => self::SHOP_A,
            'data' => ['shop_id' => self::SHOP_A, 'name' => 'Boutique Awa', 'currency' => 'XOF'],
        ];

        $handle($envelope);
        $handle($envelope);
        self::assertSame(1, (int) $this->catalog->fetchOne('SELECT count(*) FROM inbox'));
        $name = $uow->transactional(self::SHOP_A, fn () => $settings->get(self::SHOP_A));
        self::assertSame(['name' => 'Boutique Awa', 'currency' => 'XOF'], $name);

        // a broken message: the handler throws, so the inbox row is rolled back and a redelivery is handled again
        $broken = ['id' => 'evt-2', 'type' => 'account.shop.created.v1', 'shopid' => self::SHOP_B, 'data' => []];
        try {
            $handle($broken);
            self::fail('expected the handler to refuse the message');
        } catch (\Throwable) {
        }
        self::assertSame(1, (int) $this->catalog->fetchOne('SELECT count(*) FROM inbox'), 'evt-2 was not recorded');
        // and shop B cannot see shop A's settings
        self::assertNull($uow->transactional(self::SHOP_B, fn () => $settings->get(self::SHOP_A)));
    }

    public function testEndToEndAnAccountEventReachesCatalogThroughTheBroker(): void
    {
        $uow = new DbalUnitOfWork($this->catalog);
        $settings = new DbalShopSettingsRepository($this->catalog);
        $registry = new HandlerRegistry(['account.shop.created.v1' => new OnShopCreated($settings)], $uow, new DbalInbox($this->catalog), 'catalog');
        $consumer = new BrokerConsumer($this->events, 'catalog', $registry->callables(), retryDelay: 0.0);
        $consumer->start();

        // what account's worker would publish
        (new BrokerPublisher($this->events))->publish([
            'specversion' => '1.0', 'id' => 'evt-9', 'type' => 'account.shop.created.v1', 'source' => 'account',
            'subject' => self::SHOP_A, 'shopid' => self::SHOP_A,
            'data' => ['shop_id' => self::SHOP_A, 'name' => 'Boutique Awa', 'currency' => 'EUR'],
        ]);

        self::assertSame(1, $consumer->runOnce());
        self::assertSame(['name' => 'Boutique Awa', 'currency' => 'EUR'], $uow->transactional(self::SHOP_A, fn () => $settings->get(self::SHOP_A)));
        self::assertSame('done', $this->events->fetchOne("SELECT state FROM broker_deliveries WHERE consumer = 'catalog'"));
    }
}
