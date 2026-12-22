<?php

declare(strict_types=1);

namespace Gnango\Tests\Integration;

use Gnango\Account\Application\CreateShop;
use Gnango\Account\Infrastructure\DbalShopRepository;
use Gnango\Catalog\Application\OnShopCreated;
use Gnango\Catalog\Infrastructure\DbalShopSettingsRepository;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Messaging\BrokerConsumer;
use Gnango\Kernel\Messaging\BrokerPublisher;
use Gnango\Kernel\Messaging\DbalInbox;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Messaging\OutboxRelay;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Tests\TestDatabases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The two persistent services and the broker together: a shop opened in account reaches catalog. */
#[Group('integration')]
final class AccountToCatalogTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (TestDatabases::url() === null) {
            self::markTestSkipped('TEST_DATABASE_URL is not set');
        }
    }

    public static function tearDownAfterClass(): void
    {
        TestDatabases::dropAll();
    }

    public function testAShopOpenedInAccountIsKnownByCatalogThroughTheBroker(): void
    {
        $account = ConnectionFactory::create(TestDatabases::create('e2e_account', dirname(__DIR__, 2).'/services/account/migrations'));
        $catalog = ConnectionFactory::create(TestDatabases::create('e2e_catalog', dirname(__DIR__, 2).'/services/catalog/migrations'));
        $events = ConnectionFactory::create(TestDatabases::create('e2e_events'));
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));

        // catalog subscribes first (an event published before is not delivered)
        $catalogUow = new DbalUnitOfWork($catalog);
        $settings = new DbalShopSettingsRepository($catalog);
        $registry = new HandlerRegistry(['account.shop.created.v1' => new OnShopCreated($settings)], $catalogUow, new DbalInbox($catalog), 'catalog');
        $consumer = new BrokerConsumer($events, 'catalog', $registry->callables(), retryDelay: 0.0);
        $consumer->start();

        // an administrator opens the shop in account
        $create = new CreateShop(
            new DbalShopRepository($account),
            new OutboxEventBus($account, $clock, 'account'),
            $clock,
            new DbalUnitOfWork($account),
        );
        $shop = $create(new Actor('0192e3a0-0000-7000-8000-0000000000ad', null, Role::ADMIN), 'Boutique Awa', 'EUR');

        // account's worker relays it, catalog's worker handles it
        self::assertSame(2, (new OutboxRelay($account, new BrokerPublisher($events)))->runOnce(), 'the shop and its subscription; catalog only subscribed to the first');
        self::assertSame(1, $consumer->runOnce());

        $known = $catalogUow->transactional($shop->id, fn () => $settings->get($shop->id));
        self::assertSame(['name' => 'Boutique Awa', 'currency' => 'EUR'], $known);
        self::assertSame(0, $consumer->runOnce(), 'nothing is delivered twice');
        $account->close();
        $catalog->close();
        $events->close();
    }
}
