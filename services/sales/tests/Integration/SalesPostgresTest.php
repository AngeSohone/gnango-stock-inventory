<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Tests\TestDatabases;
use Gnango\Sales\Application\CancelOrder;
use Gnango\Sales\Application\ListOrders;
use Gnango\Sales\Application\OnProductCreated;
use Gnango\Sales\Application\PayOrder;
use Gnango\Sales\Application\PlaceOrder;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalVariantRefRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class SalesPostgresTest extends TestCase
{
    private const SHOP_A = '0192e3a0-0000-7000-8000-0000000000a1';
    private const SHOP_B = '0192e3a0-0000-7000-8000-0000000000a2';
    private const V1 = '0192e3a0-0000-7000-8000-0000000000b1';
    private const V2 = '0192e3a0-0000-7000-8000-0000000000b2';

    private static string $url = '';
    private Connection $connection;
    private DbalUnitOfWork $uow;
    private DbalOrderRepository $orders;
    private DbalVariantRefRepository $variants;
    private FixedClock $clock;
    private OutboxEventBus $events;

    public static function setUpBeforeClass(): void
    {
        if (TestDatabases::url() === null) {
            self::markTestSkipped('TEST_DATABASE_URL is not set');
        }
        self::$url = TestDatabases::create('sales_test', dirname(__DIR__, 2).'/migrations');
    }

    public static function tearDownAfterClass(): void
    {
        TestDatabases::dropAll();
    }

    protected function setUp(): void
    {
        $this->connection = ConnectionFactory::create(self::$url);
        $this->connection->executeStatement('TRUNCATE order_lines, orders, variant_refs, outbox, inbox CASCADE');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->uow = new DbalUnitOfWork($this->connection);
        $this->orders = new DbalOrderRepository($this->connection);
        $this->variants = new DbalVariantRefRepository($this->connection);
        $this->events = new OutboxEventBus($this->connection, $this->clock, 'sales');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function seller(string $shop): Actor
    {
        return new Actor('0192e3a0-0000-7000-8000-000000000001', $shop, Role::VENDOR);
    }

    private function catalog(string $shop): void
    {
        $this->uow->transactional($shop, fn () => (new OnProductCreated($this->variants))(['data' => [
            'product_id' => '0192e3a0-0000-7000-8000-0000000000d1', 'shop_id' => $shop, 'name' => 'Wax', 'skus' => [],
            'variants' => [
                ['id' => self::V1, 'sku' => 'WAX-1', 'name' => 'Bleu', 'price' => ['amount' => 15000, 'currency' => 'XOF']],
                ['id' => self::V2, 'sku' => 'WAX-2', 'name' => null, 'price' => ['amount' => 500, 'currency' => 'XOF']],
            ],
        ]]));
    }

    private function place(string $shop): string
    {
        return (new PlaceOrder($this->orders, $this->variants, $this->clock, $this->uow))(
            $this->seller($shop),
            [['variant_id' => self::V1, 'quantity' => 2], ['variant_id' => self::V2, 'quantity' => 3]],
        )->id;
    }

    private function pay(string $shop, string $id, PaymentMethod $method = PaymentMethod::CASH): void
    {
        (new PayOrder($this->orders, $this->events, $this->clock, $this->uow))($this->seller($shop), $id, $method);
    }

    public function testAnOrderRoundTripsWithItsLinesAtTheCatalogPrices(): void
    {
        $this->catalog(self::SHOP_A);
        $id = $this->place(self::SHOP_A);
        $order = (new ListOrders($this->orders, $this->uow))->one($this->seller(self::SHOP_A), $id);
        self::assertSame([31500, 2, 'Wax - Bleu', OrderStatus::PENDING], [$order->total()->amount, count($order->lines), $order->lines[0]->label, $order->status()]);
        self::assertSame(3, $order->lines[1]->quantity);
    }

    public function testPayingCommitsTheOrderAndItsEventTogetherAndOnlyOnce(): void
    {
        $this->catalog(self::SHOP_A);
        $id = $this->place(self::SHOP_A);
        $this->pay(self::SHOP_A, $id, PaymentMethod::MOBILE_MONEY);
        try {
            $this->pay(self::SHOP_A, $id);
            self::fail('expected InvalidOrderState');
        } catch (InvalidOrderState) {
        }
        $order = (new ListOrders($this->orders, $this->uow))->one($this->seller(self::SHOP_A), $id);
        self::assertSame([OrderStatus::PAID, PaymentMethod::MOBILE_MONEY, 2], [$order->status(), $order->method(), $order->version()]);
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM outbox'));
        $envelope = json_decode((string) $this->connection->fetchOne('SELECT envelope FROM outbox'), true);
        self::assertSame(['sales.order.paid.v1', self::SHOP_A, 31500, [self::V1, 2]], [$envelope['type'], $envelope['shopid'], $envelope['data']['total']['amount'], [$envelope['data']['lines'][0]['variant_id'], $envelope['data']['lines'][0]['quantity']]]);
    }

    public function testACancelledOrderCannotBePaid(): void
    {
        $this->catalog(self::SHOP_A);
        $id = $this->place(self::SHOP_A);
        (new CancelOrder($this->orders, $this->events, $this->uow))($this->seller(self::SHOP_A), $id);
        $this->expectException(InvalidOrderState::class);
        $this->pay(self::SHOP_A, $id);
    }

    public function testAPriceChangeNeverRewritesAPastOrder(): void
    {
        $this->catalog(self::SHOP_A);
        $id = $this->place(self::SHOP_A);
        $this->uow->transactional(self::SHOP_A, fn () => $this->variants->save(self::SHOP_A, self::V1, '0192e3a0-0000-7000-8000-0000000000d1', 'WAX-1', 'Wax - Bleu', 99999, 'XOF'));
        $order = (new ListOrders($this->orders, $this->uow))->one($this->seller(self::SHOP_A), $id);
        self::assertSame(15000, $order->lines[0]->unitPrice->amount);
    }

    public function testRowLevelSecurityKeepsShopsApart(): void
    {
        $this->catalog(self::SHOP_A);
        $id = $this->place(self::SHOP_A);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM orders'), 'no scope: nothing visible');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM order_lines'));
        self::assertSame([], (new ListOrders($this->orders, $this->uow))($this->seller(self::SHOP_B)));
        $this->expectException(NotFound::class);
        $this->pay(self::SHOP_B, $id);
    }

    public function testAnUnknownVariantRollsTheWholeOrderBack(): void
    {
        $this->catalog(self::SHOP_A);
        try {
            (new PlaceOrder($this->orders, $this->variants, $this->clock, $this->uow))($this->seller(self::SHOP_A), [['variant_id' => self::V1, 'quantity' => 1], ['variant_id' => '0192e3a0-0000-7000-8000-0000000000ff', 'quantity' => 1]]);
            self::fail('expected NotFound');
        } catch (NotFound) {
        }
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM orders'));
    }
}
