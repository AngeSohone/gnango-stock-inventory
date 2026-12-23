<?php

declare(strict_types=1);

namespace Gnango\Tests\Integration;

use Gnango\Inventory\Tests\Integration\Wiring;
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
use Gnango\Sales\Application\Checkout;
use Gnango\Sales\Application\Completion;
use Gnango\Sales\Application\Customers;
use Gnango\Sales\Application\Numbers;
use Gnango\Sales\Application\Payments\PaymentMethods;
use Gnango\Sales\Application\Projections;
use Gnango\Sales\Application\ShopSaleLine;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Infrastructure\DbalAvailabilityRepository;
use Gnango\Sales\Infrastructure\DbalCategoryRepository;
use Gnango\Sales\Infrastructure\DbalCustomerRepository;
use Gnango\Sales\Infrastructure\DbalIdempotencyStore;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalPaymentRepository;
use Gnango\Sales\Infrastructure\DbalProductRepository;
use Gnango\Sales\Infrastructure\DbalSaleRepository;
use Gnango\Sales\Infrastructure\DbalSequenceRepository;
use Gnango\Sales\Infrastructure\DbalShopRepository;
use Gnango\Sales\Infrastructure\Payments\FakePaymentGateway;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Orders placed, paid and cancelled in sales hold, leave and give back the stock of inventory, through the outbox and the broker. */
#[Group('integration')]
final class SalesToInventoryTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const PRODUCT = '0192e3a0-0000-7000-8000-0000000000d1';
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

    public function testAnOrderHoldsThenLeavesTheStockAndACancelGivesItBack(): void
    {
        $root = dirname(__DIR__, 2).'/services';
        $sales = ConnectionFactory::create(TestDatabases::create('e2e_sales', $root.'/sales/migrations'));
        $inventory = ConnectionFactory::create(TestDatabases::create('e2e_inventory', $root.'/inventory/migrations'));
        $events = ConnectionFactory::create(TestDatabases::create('e2e_events'));
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $seller = new Actor('0192e3a0-0000-7000-8000-000000000001', self::SHOP, Role::VENDOR);
        $owner = new Actor('0192e3a0-0000-7000-8000-000000000002', self::SHOP, Role::OWNER);

        // what catalog told inventory about the variant
        $catalogData = ['product_id' => self::PRODUCT, 'shop_id' => self::SHOP, 'name' => 'Wax', 'skus' => ['WAX-1'], 'variants' => [
            ['id' => self::VARIANT, 'sku' => 'WAX-1', 'name' => 'Bleu', 'price' => ['amount' => 15000, 'currency' => 'XOF']],
        ]];
        $wiring = new Wiring($inventory, $clock);
        $wiring->uow->transactional(self::SHOP, fn () => $wiring->handlers()['catalog.product.created.v1'](['data' => $catalogData + ['active' => true]]));
        $handlers = $wiring->handlers();
        $registry = new HandlerRegistry(
            ['sales.order.placed.v1' => $handlers['sales.order.placed.v1'], 'sales.order.paid.v1' => $handlers['sales.order.paid.v1'], 'sales.order.cancelled.v1' => $handlers['sales.order.cancelled.v1']],
            $wiring->uow,
            new DbalInbox($inventory),
            'inventory',
        );
        $consumer = new BrokerConsumer($events, 'inventory', $registry->callables(), retryDelay: 0.0);
        $consumer->start();
        $relay = new OutboxRelay($sales, new BrokerPublisher($events));
        $flush = static function () use ($relay, $consumer): void {
            $relay->runOnce();
            while ($consumer->runOnce() > 0) {
            }
        };

        // what account and catalog told sales
        $salesUow = new DbalUnitOfWork($sales);
        $shops = new DbalShopRepository($sales);
        $orders = new DbalOrderRepository($sales);
        $projections = new Projections($shops, new DbalCategoryRepository($sales), new DbalProductRepository($sales), new DbalAvailabilityRepository($sales), $orders);
        $salesUow->transactional(self::SHOP, function () use ($projections): void {
            $projections->shopChanged(['shopid' => self::SHOP, 'data' => ['name' => 'Boutique', 'currency' => 'XOF', 'country' => 'SN', 'slug' => 'awa']]);
            $projections->subscriptionChanged(['shopid' => self::SHOP, 'aggregateversion' => 1, 'data' => ['status' => 'active', 'features' => ['payments.spi'], 'spi_merchant_id' => 'm-1']]);
            $projections->productChanged(['shopid' => self::SHOP, 'subject' => self::PRODUCT, 'aggregateversion' => 1, 'type' => 'catalog.product.updated.v1', 'data' => [
                'name' => 'Wax', 'active' => true, 'published' => true,
                'variants' => [['variant_id' => self::VARIANT, 'sku' => 'WAX-1', 'attributes' => ['Bleu'], 'active' => true, 'prices' => [['amount' => 15000, 'currency' => 'XOF']]]],
            ]]);
        });

        $salesEvents = new OutboxEventBus($sales, $clock, 'sales');
        $numbers = new Numbers(new DbalSequenceRepository($sales));
        $customerRepository = new DbalCustomerRepository($sales);
        $saleRepository = new DbalSaleRepository($sales);
        $customers = new Customers($customerRepository, $shops, $salesEvents, $clock, $salesUow);
        $checkout = new Checkout(
            $shops, new DbalProductRepository($sales), $customerRepository, $orders, $saleRepository, new DbalPaymentRepository($sales), new DbalIdempotencyStore($sales),
            $customers, new Completion($saleRepository, $numbers, $customers, $salesEvents), new PaymentMethods(new FakePaymentGateway()), $numbers, $salesEvents, $clock, $salesUow,
        );

        // ten in stock (opening)
        $wiring->stock->adjust($owner, self::VARIANT, 10, \Gnango\Inventory\Domain\MovementReason::ADJUSTMENT, null, null, null, 'open');

        // a customer orders 4 online: the units are held, not yet gone
        [$order] = $checkout->place(self::SHOP, 'k-online', [['variant_id' => self::VARIANT, 'quantity' => 4]], '+221771111111', 'Moussa', Channel::WEB, DeliveryAddress::of('Rue 12', 'Dakar', 'SN'));
        $flush();
        $item = $wiring->stock->list($owner)[0];
        self::assertSame([10, 4, 6], [$item->onHand(), $item->reserved(), $item->available()]);

        // a seller sells 2 over the counter: paid at once, they leave the stock
        $checkout->recordSale($seller, 'k-shop', [new ShopSaleLine(self::VARIANT, 2)], '+221770000000', 'Awa', PaymentMethod::CASH);
        $flush();
        $item = $wiring->stock->list($owner)[0];
        self::assertSame([8, 4, 4], [$item->onHand(), $item->reserved(), $item->available()]);

        // the online order is cancelled: the four held units are free again
        $salesUow->transactional(self::SHOP, function () use ($orders, $order, $salesEvents): void {
            $found = $orders->get(self::SHOP, $order->id, lock: true);
            self::assertNotNull($found);
            $found->cancel();
            $orders->save($found);
            $salesEvents->publish($found->pullEvents());
        });
        $flush();
        $item = $wiring->stock->list($owner)[0];
        self::assertSame([8, 0, 8], [$item->onHand(), $item->reserved(), $item->available()]);
        $sales->close();
        $inventory->close();
        $events->close();
    }
}
