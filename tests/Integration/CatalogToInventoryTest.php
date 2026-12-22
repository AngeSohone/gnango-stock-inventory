<?php

declare(strict_types=1);

namespace Gnango\Tests\Integration;

use Gnango\Catalog\Application\Products;
use Gnango\Catalog\Domain\VariantSpec;
use Gnango\Catalog\Infrastructure\DbalCategoryRepository;
use Gnango\Catalog\Infrastructure\DbalProductRepository;
use Gnango\Catalog\Infrastructure\DbalProviderRepository;
use Gnango\Catalog\Infrastructure\DbalShopSettingsRepository;
use Gnango\Inventory\Application\AdjustStock;
use Gnango\Inventory\Application\DefaultLocation;
use Gnango\Inventory\Application\OnProductCreated;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Infrastructure\DbalStockRepository;
use Gnango\Inventory\Infrastructure\DbalVariantRefRepository;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Messaging\BrokerConsumer;
use Gnango\Kernel\Messaging\BrokerPublisher;
use Gnango\Kernel\Messaging\DbalInbox;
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

/** A product created in catalog can be stocked in inventory, once the broker carried its event. */
#[Group('integration')]
final class CatalogToInventoryTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';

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

    public function testAVariantCreatedInCatalogCanBeStockedInInventory(): void
    {
        $root = dirname(__DIR__, 2).'/services';
        $catalog = ConnectionFactory::create(TestDatabases::create('e2e_catalog', $root.'/catalog/migrations'));
        $inventory = ConnectionFactory::create(TestDatabases::create('e2e_inventory', $root.'/inventory/migrations'));
        $events = ConnectionFactory::create(TestDatabases::create('e2e_events'));
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));

        $uow = new DbalUnitOfWork($inventory);
        $variants = new DbalVariantRefRepository($inventory);
        $stock = new DbalStockRepository($inventory);
        $registry = new HandlerRegistry(['catalog.product.created.v1' => new OnProductCreated($variants)], $uow, new DbalInbox($inventory), 'inventory');
        $consumer = new BrokerConsumer($events, 'inventory', $registry->callables(), retryDelay: 0.0);
        $consumer->start();

        $owner = new Actor('0192e3a0-0000-7000-8000-000000000001', self::SHOP, Role::OWNER);
        $settings = new DbalShopSettingsRepository($catalog);
        (new DbalUnitOfWork($catalog))->transactional(self::SHOP, fn () => $settings->save(self::SHOP, 'Shop', 'XOF', null));
        $product = (new Products(
            new DbalProductRepository($catalog),
            new DbalCategoryRepository($catalog),
            new DbalProviderRepository($catalog),
            $settings,
            new OutboxEventBus($catalog, $clock, 'catalog'),
            $clock,
            new DbalUnitOfWork($catalog),
        ))->create($owner, 'Wax Hollandais', [new VariantSpec([Money::of(15000, 'XOF')], 'WAX-1', title: 'Bleu')]);
        self::assertSame(1, (new OutboxRelay($catalog, new BrokerPublisher($events)))->runOnce());
        self::assertSame(1, $consumer->runOnce());

        $adjust = new AdjustStock($stock, new DefaultLocation($stock), $variants, new OutboxEventBus($inventory, $clock, 'inventory'), $clock, $uow);
        $result = $adjust($owner, $product->variants()[0]->id, 20, MovementReason::OPENING);
        self::assertSame([20, 'Wax Hollandais - Bleu'], [$result['item']->onHand(), $result['item']->label]);
        $catalog->close();
        $inventory->close();
        $events->close();
    }
}
