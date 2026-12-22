<?php

declare(strict_types=1);

namespace Gnango\Tests\Integration;

use Gnango\Inventory\Application\DefaultLocation;
use Gnango\Inventory\Application\ListStock;
use Gnango\Inventory\Application\OnOrderPaid;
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
use Gnango\Sales\Application\OnProductCreated as SalesOnProductCreated;
use Gnango\Sales\Application\PayOrder;
use Gnango\Sales\Application\PlaceOrder;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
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
        $salesUow->transactional(self::SHOP, fn () => (new SalesOnProductCreated($salesVariants))($catalogEvent));

        $uow = new DbalUnitOfWork($inventory);
        $stock = new DbalStockRepository($inventory);
        $variants = new InventoryVariants($inventory);
        $uow->transactional(self::SHOP, fn () => (new \Gnango\Inventory\Application\OnProductCreated($variants))($catalogEvent));
        $registry = new HandlerRegistry(
            ['sales.order.paid.v1' => new OnOrderPaid($stock, $variants, new DefaultLocation($stock), new OutboxEventBus($inventory, $clock, 'inventory'), $clock)],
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
        $order = (new PlaceOrder($orders, $salesVariants, $clock, $salesUow))($seller, [['variant_id' => self::VARIANT, 'quantity' => 4]]);
        (new PayOrder($orders, new OutboxEventBus($sales, $clock, 'sales'), $clock, $salesUow))($seller, $order->id, PaymentMethod::CASH);

        self::assertSame(1, (new OutboxRelay($sales, new BrokerPublisher($events)))->runOnce());
        self::assertSame(1, $consumer->runOnce());
        self::assertSame(0, $consumer->runOnce(), 'nothing is delivered twice');

        $item = (new ListStock($stock, $uow))(new Actor('0192e3a0-0000-7000-8000-000000000002', self::SHOP, Role::OWNER))[0];
        self::assertSame(6, $item->onHand());
        $sales->close();
        $inventory->close();
        $events->close();
    }
}
