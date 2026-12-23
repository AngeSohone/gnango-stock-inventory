<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Tests\TestDatabases;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\CategoryRef;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\Expense;
use Gnango\Sales\Domain\ExpenseCategory;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ProductRef;
use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\VariantInfo;
use Gnango\Sales\Infrastructure\DbalAvailabilityRepository;
use Gnango\Sales\Infrastructure\DbalCategoryRepository;
use Gnango\Sales\Infrastructure\DbalCustomerRepository;
use Gnango\Sales\Infrastructure\DbalExpenseRepository;
use Gnango\Sales\Infrastructure\DbalIdempotencyStore;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalPaymentRepository;
use Gnango\Sales\Infrastructure\DbalProductRepository;
use Gnango\Sales\Infrastructure\DbalSaleRepository;
use Gnango\Sales\Infrastructure\DbalSequenceRepository;
use Gnango\Sales\Infrastructure\DbalShopRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The migrations and the repositories on a real PostgreSQL, row-level security included (`make test-integration`). */
#[Group('integration')]
final class SalesPostgresTest extends TestCase
{
    private const SHOP_A = '0192e3a0-0000-7000-8000-0000000000a1';
    private const SHOP_B = '0192e3a0-0000-7000-8000-0000000000a2';
    private const PRODUCT = '0192e3a0-0000-7000-8000-0000000000d1';
    private const V1 = '0192e3a0-0000-7000-8000-0000000000b1';
    private const USER = '0192e3a0-0000-7000-8000-000000000001';

    private static string $url = '';
    private Connection $connection;
    private DbalUnitOfWork $uow;
    private FixedClock $clock;
    private DbalShopRepository $shops;
    private DbalProductRepository $products;
    private DbalCategoryRepository $categories;
    private DbalAvailabilityRepository $availability;
    private DbalCustomerRepository $customers;
    private DbalOrderRepository $orders;
    private DbalPaymentRepository $payments;
    private DbalSaleRepository $sales;
    private DbalIdempotencyStore $idempotency;
    private DbalSequenceRepository $sequences;
    private DbalExpenseRepository $expenses;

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
        $this->connection->executeStatement('TRUNCATE orders, payments, sales, customers, expenses, product_refs, category_refs, availability, shop_profiles, idempotency_keys, outbox, inbox CASCADE');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->uow = new DbalUnitOfWork($this->connection);
        $this->shops = new DbalShopRepository($this->connection);
        $this->products = new DbalProductRepository($this->connection);
        $this->categories = new DbalCategoryRepository($this->connection);
        $this->availability = new DbalAvailabilityRepository($this->connection);
        $this->customers = new DbalCustomerRepository($this->connection);
        $this->orders = new DbalOrderRepository($this->connection);
        $this->payments = new DbalPaymentRepository($this->connection);
        $this->sales = new DbalSaleRepository($this->connection);
        $this->idempotency = new DbalIdempotencyStore($this->connection);
        $this->sequences = new DbalSequenceRepository($this->connection);
        $this->expenses = new DbalExpenseRepository($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function order(string $shop, string $number, Customer $customer): Order
    {
        return Order::place(
            $shop, $number, Channel::WEB, new Buyer($customer->id, 'Awa', '+221770000000', null, 'awa@example.com'),
            [new OrderLine(self::V1, self::PRODUCT, 'Pagne', 2, Money::of(15000, 'XOF'), 1800)],
            Currency::XOF, $this->clock->now(), delivery: DeliveryAddress::of('Rue 12', 'Dakar', 'SN'), deliveryFee: Money::of(1000, 'XOF'),
        );
    }

    public function testAShopProfileProductsAndStockAreKeptAndVersioned(): void
    {
        $this->uow->transactional(self::SHOP_A, function (): void {
            $shop = $this->shops->lock(self::SHOP_A);
            $shop->name = 'Boutique Awa';
            $shop->slug = 'awa';
            $shop->currency = Currency::XOF;
            $shop->country = 'SN';
            $shop->features = ['analytics', 'payments.spi'];
            $shop->manualPayments = ['paypal' => 'https://paypal.me/awa'];
            $this->shops->save($shop);
            $this->categories->upsert(new CategoryRef('0192e3a0-0000-7000-8000-0000000000e1', self::SHOP_A, 'Tissus', null, 1));
            $this->products->upsert(new ProductRef(self::PRODUCT, self::SHOP_A, 'Pagne', null, 'Awa', ['https://cdn.example/p.jpg'], null, true, true, [self::V1 => new VariantInfo('WAX-1', ['Bleu'], [Money::of(15000, 'XOF')], null)], 3));
            $this->availability->set(self::SHOP_A, self::V1, '0192e3a0-0000-7000-8000-0000000000c1', 9, 2);
            $this->availability->set(self::SHOP_A, self::V1, '0192e3a0-0000-7000-8000-0000000000c1', 99, 1); // late
        });
        $this->uow->transactional(self::SHOP_A, function (): void {
            $shop = $this->shops->get(self::SHOP_A);
            self::assertSame(['Boutique Awa', 'awa', ['analytics', 'payments.spi']], [$shop?->name, $shop?->slug, $shop?->features]);
            self::assertSame('https://paypal.me/awa', $shop->manualPayments['paypal']);
            $product = $this->products->get(self::SHOP_A, self::PRODUCT);
            self::assertSame([3, 'WAX-1'], [$product?->version, $product->variants[self::V1]->sku]);
            self::assertSame([self::V1 => 9], $this->availability->available(self::SHOP_A, [self::V1]));
        });
        self::assertSame('awa', $this->uow->system(fn () => $this->shops->bySlug('awa'))?->slug);
    }

    public function testAnOrderItsPaymentItsSaleAndItsCustomerRoundTrip(): void
    {
        $this->uow->transactional(self::SHOP_A, function (): void {
            $customer = Customer::create(self::SHOP_A, '+221770000000', 'Awa', $this->clock->now(), 'awa@example.com');
            $this->customers->add($customer);
            $order = $this->order(self::SHOP_A, 'C-000001', $customer);
            $this->orders->add($order);
            $payment = Payment::online($order, PaymentMethod::SPI, $this->clock->now());
            $payment->started('prov-1', 'https://pay.example/1');
            $this->payments->add($payment);

            $order->stockHeld($this->clock->now()->add(new \DateInterval('PT20M')));
            $this->orders->save($order);
            $found = $this->orders->get(self::SHOP_A, $order->id, lock: true);
            self::assertSame([OrderStatus::AWAITING_PAYMENT, 31000], [$found?->status, $found->total()->amount]);
            self::assertSame($order->id, $this->orders->byToken($order->token)?->id);
            self::assertSame('prov-1', $this->payments->forOrder(self::SHOP_A, $order->id)[0]->providerRef);

            $found->markPaid($this->clock->now());
            $payment->confirm($this->clock->now());
            $this->orders->save($found);
            $this->payments->save($payment);
            $sale = Sale::of($found, $payment, '2026-000001');
            $this->sales->add($sale);
            self::assertSame($sale->id, $this->sales->forOrder(self::SHOP_A, $order->id)?->id);
            self::assertCount(1, $this->sales->between(self::SHOP_A, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2027-01-01')));
            self::assertSame($customer->id, $this->customers->byPhone(self::SHOP_A, '+221770000000')?->id);
            self::assertCount(1, $this->orders->search(self::SHOP_A, OrderStatus::PAID, null, null, null, 10));
        });
    }

    public function testRowLevelSecurityKeepsShopsApart(): void
    {
        $this->uow->transactional(self::SHOP_A, function (): void {
            $customer = Customer::create(self::SHOP_A, '+221770000000', 'Awa', $this->clock->now());
            $this->customers->add($customer);
            $this->orders->add($this->order(self::SHOP_A, 'C-000001', $customer));
        });
        $this->uow->transactional(self::SHOP_B, function (): void {
            self::assertSame([], $this->orders->search(self::SHOP_B, null, null, null, null, 10));
            self::assertNull($this->customers->byPhone(self::SHOP_B, '+221770000000'));
        });
    }

    public function testNumbersAndIdempotencyKeys(): void
    {
        $this->uow->transactional(self::SHOP_A, function (): void {
            self::assertSame([1, 2], [$this->sequences->next(self::SHOP_A, 'order', 0), $this->sequences->next(self::SHOP_A, 'order', 0)]);
            self::assertNull($this->idempotency->find(self::SHOP_A, 'sales.sale', 'k1'));
            $this->idempotency->remember(self::SHOP_A, 'sales.sale', 'k1', ['sale_id' => 'x'], $this->clock->now());
            self::assertSame(['sale_id' => 'x'], $this->idempotency->find(self::SHOP_A, 'sales.sale', 'k1'));
        });
    }

    public function testExpensesAreListedNewestFirst(): void
    {
        $this->uow->transactional(self::SHOP_A, function (): void {
            $this->expenses->add(Expense::record(self::SHOP_A, new \DateTimeImmutable('2026-12-01'), ExpenseCategory::RENT, 'Loyer', Money::of(5000, 'XOF'), self::USER));
            $this->expenses->add(Expense::record(self::SHOP_A, new \DateTimeImmutable('2026-12-03'), ExpenseCategory::TRANSPORT, 'Taxi', Money::of(1500, 'XOF'), self::USER));
            $rows = $this->expenses->between(self::SHOP_A, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2027-01-01'), 10);
            self::assertSame(['Taxi', 'Loyer'], array_map(static fn (Expense $e): string => $e->label, $rows));
        });
    }
}
