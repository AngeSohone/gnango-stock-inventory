<?php

declare(strict_types=1);

namespace Gnango\Tests\Integration;

use Gnango\Inventory\Application\DefaultLocation;
use Gnango\Inventory\Application\ListStock;
use Gnango\Inventory\Application\OnOrderPaid;
use Gnango\Inventory\Application\OnOrderRefunded;
use Gnango\Inventory\Infrastructure\DbalStockRepository;
use Gnango\Inventory\Infrastructure\DbalVariantRefRepository as InventoryVariants;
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
use Gnango\Sales\Application\LineBuilder;
use Gnango\Sales\Application\ManageOrders;
use Gnango\Sales\Application\Numbers;
use Gnango\Sales\Application\OnProductCreated as SalesOnProductCreated;
use Gnango\Sales\Application\OnShopCreated as SalesOnShopCreated;
use Gnango\Sales\Application\RecordShopSale;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalProfileRepository;
use Gnango\Sales\Infrastructure\DbalSequenceRepository;
use Gnango\Sales\Infrastructure\DbalVariantRefRepository as SalesVariants;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** A sale paid in sales leaves the stock of inventory, through the outbox and the broker. */
#[Group('integration')]
final class SalesToInventoryTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const VARIANT = '0192e3a0-0000-7000-8000-0000000000b1';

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

    public function testPayingAnOrderInSalesDecrementsTheStockInInventory(): void
    {
        $root = dirname(__DIR__, 2).'/services';
        $sales = ConnectionFactory::create(TestDatabases::create('e2e_sales', $root.'/sales/migrations'));
        $inventory = ConnectionFactory::create(TestDatabases::create('e2e_inventory', $root.'/inventory/migrations'));
        $events = ConnectionFactory::create(TestDatabases::create('e2e_events'));
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $seller = new Actor('0192e3a0-0000-7000-8000-000000000001', self::SHOP, Role::VENDOR);

        // what catalog told both services about the variant
        $catalogEvent = ['data' => ['product_id' => '0192e3a0-0000-7000-8000-0000000000d1', 'shop_id' => self::SHOP, 'name' => 'Wax', 'skus' => ['WAX-1'], 'variants' => [
            ['id' => self::VARIANT, 'sku' => 'WAX-1', 'name' => 'Bleu', 'price' => ['amount' => 15000, 'currency' => 'XOF']],
        ]]];
        $salesUow = new DbalUnitOfWork($sales);
        $salesVariants = new SalesVariants($sales);
        $salesProfiles = new DbalProfileRepository($sales);
        $salesUow->transactional(self::SHOP, function () use ($salesVariants, $salesProfiles, $catalogEvent): void {
            (new SalesOnShopCreated($salesProfiles))(['data' => ['shop_id' => self::SHOP, 'name' => 'Boutique', 'currency' => 'XOF']]);
            (new SalesOnProductCreated($salesVariants))($catalogEvent);
        });

        $uow = new DbalUnitOfWork($inventory);
        $stock = new DbalStockRepository($inventory);
        $variants = new InventoryVariants($inventory);
        $uow->transactional(self::SHOP, fn () => (new \Gnango\Inventory\Application\OnProductCreated($variants))($catalogEvent));
        $registry = new HandlerRegistry(
            ['sales.order.paid.v1' => new OnOrderPaid($stock, $variants, new DefaultLocation($stock), new OutboxEventBus($inventory, $clock, 'inventory'), $clock), 'sales.order.refunded.v1' => new OnOrderRefunded($stock, $variants, new DefaultLocation($stock), new OutboxEventBus($inventory, $clock, 'inventory'), $clock)],
            $uow,
            new DbalInbox($inventory),
            'inventory',
        );
        $consumer = new BrokerConsumer($events, 'inventory', $registry->callables(), retryDelay: 0.0);
        $consumer->start();

        // ten in stock (opening), then a seller sells 4 and the sale is paid
        (new \Gnango\Inventory\Application\AdjustStock($stock, new DefaultLocation($stock), $variants, new OutboxEventBus($inventory, $clock, 'inventory'), $clock, $uow))(
            new Actor('0192e3a0-0000-7000-8000-000000000002', self::SHOP, Role::OWNER),
            self::VARIANT,
            10,
            \Gnango\Inventory\Domain\MovementReason::OPENING,
        );
        $orders = new DbalOrderRepository($sales);
        $salesEvents = new OutboxEventBus($sales, $clock, 'sales');
        $numbers = new Numbers(new DbalSequenceRepository($sales));
        $customers = new \Gnango\Sales\Application\Customers(new \Gnango\Sales\Infrastructure\DbalCustomerRepository($sales), $salesEvents, $clock, $salesUow);
        $order = (new RecordShopSale($orders, $salesProfiles, new LineBuilder($salesVariants), $numbers, $customers, new \Gnango\Sales\Application\Settlement($numbers, $customers, $clock), $salesEvents, $clock, $salesUow))(
            $seller,
            Channel::STORE,
            Buyer::of('Awa', '+221770000000'),
            [['variant_id' => self::VARIANT, 'quantity' => 4]],
            PaymentMethod::CASH,
        );

        // customer + created + paid are in the outbox; the relay sends all three, inventory only subscribed to the paid one
        self::assertSame(3, (new OutboxRelay($sales, new BrokerPublisher($events)))->runOnce());
        self::assertSame(1, $consumer->runOnce());
        self::assertSame(0, $consumer->runOnce(), 'nothing is delivered twice');
        $owner = new Actor('0192e3a0-0000-7000-8000-000000000002', self::SHOP, Role::OWNER);
        self::assertSame(6, (new ListStock($stock, $uow))($owner)[0]->onHand());

        // the owner refunds the sale: the four units come back
        (new ManageOrders($orders, $salesProfiles, $salesEvents, $clock, $salesUow))->refund($owner, $order->id, 'goods returned');
        self::assertSame(1, (new OutboxRelay($sales, new BrokerPublisher($events)))->runOnce());
        self::assertSame(1, $consumer->runOnce());
        $item = (new ListStock($stock, $uow))($owner)[0];
        self::assertSame(10, $item->onHand());
        $sales->close();
        $inventory->close();
        $events->close();
    }
}
