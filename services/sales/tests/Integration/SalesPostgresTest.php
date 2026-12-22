<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Tests\TestDatabases;
use Gnango\Sales\Application\Analytics;
use Gnango\Sales\Application\Checkout;
use Gnango\Sales\Application\Customers;
use Gnango\Sales\Application\Expenses;
use Gnango\Sales\Application\LineBuilder;
use Gnango\Sales\Application\ManageOrders;
use Gnango\Sales\Application\ManualPayment;
use Gnango\Sales\Application\Numbers;
use Gnango\Sales\Application\OnProductCreated;
use Gnango\Sales\Application\OnShopCreated;
use Gnango\Sales\Application\OnSubscriptionChanged;
use Gnango\Sales\Application\Payments\ConfirmPayment;
use Gnango\Sales\Application\Payments\HandleStripeEvent;
use Gnango\Sales\Application\Payments\OnlinePayment;
use Gnango\Sales\Application\Payments\PaymentMethods;
use Gnango\Sales\Application\RecordShopSale;
use Gnango\Sales\Application\Reviews;
use Gnango\Sales\Application\Settings;
use Gnango\Sales\Application\Settlement;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\DeliveryOption;
use Gnango\Sales\Domain\ExpenseCategory;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentStatus;
use Gnango\Sales\Infrastructure\DbalCustomerRepository;
use Gnango\Sales\Infrastructure\DbalExpenseRepository;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalPaymentRepository;
use Gnango\Sales\Infrastructure\DbalProfileRepository;
use Gnango\Sales\Infrastructure\DbalReviewRepository;
use Gnango\Sales\Infrastructure\DbalSequenceRepository;
use Gnango\Sales\Infrastructure\DbalVariantRefRepository;
use Gnango\Sales\Infrastructure\Payments\FakePaymentGateway;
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
    private DbalProfileRepository $profiles;
    private DbalVariantRefRepository $variants;
    private Numbers $numbers;
    private OutboxEventBus $events;
    private FixedClock $clock;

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
        $this->connection->executeStatement('TRUNCATE payments, expenses, reviews, customers, order_lines, orders, variant_refs, shop_profiles, counters, outbox, inbox CASCADE');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->uow = new DbalUnitOfWork($this->connection);
        $this->orders = new DbalOrderRepository($this->connection);
        $this->profiles = new DbalProfileRepository($this->connection);
        $this->variants = new DbalVariantRefRepository($this->connection);
        $this->numbers = new Numbers(new DbalSequenceRepository($this->connection));
        $this->events = new OutboxEventBus($this->connection, $this->clock, 'sales');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function actor(string $shop, Role $role = Role::OWNER): Actor
    {
        return new Actor('0192e3a0-0000-7000-8000-000000000001', $shop, $role);
    }

    private function know(string $shop, string $currency = 'XOF'): void
    {
        $this->uow->transactional($shop, function () use ($shop, $currency): void {
            (new OnShopCreated($this->profiles))(['data' => ['shop_id' => $shop, 'name' => 'Boutique', 'currency' => $currency]]);
            (new OnProductCreated($this->variants))(['data' => [
                'product_id' => '0192e3a0-0000-7000-8000-0000000000d1', 'shop_id' => $shop, 'name' => 'Wax', 'skus' => [],
                'variants' => [
                    ['id' => $this->variant($shop, 1), 'sku' => 'WAX-1', 'name' => 'Bleu', 'price' => ['amount' => 15000, 'currency' => $currency]],
                    ['id' => $this->variant($shop, 2), 'sku' => 'WAX-2', 'name' => null, 'price' => ['amount' => 500, 'currency' => $currency]],
                ],
            ]]);
        });
    }

    /** Variant ids are global: another shop has its own. */
    private function variant(string $shop, int $n): string
    {
        return $shop === self::SHOP_A ? ($n === 1 ? self::V1 : self::V2) : '0192e3a0-0000-7000-8000-0000000000c'.$n;
    }

    /** @return list<array{variant_id: string, quantity: int}> */
    private function items(string $shop = self::SHOP_A): array
    {
        return [['variant_id' => $this->variant($shop, 1), 'quantity' => 2], ['variant_id' => $this->variant($shop, 2), 'quantity' => 3]];
    }

    private function record(string $shop, PaymentMethod $method = PaymentMethod::CASH): string
    {
        $record = new RecordShopSale($this->orders, $this->profiles, new LineBuilder($this->variants), $this->numbers, $this->customers(), $this->settlement(), $this->events, $this->clock, $this->uow);

        return $record($this->actor($shop, Role::VENDOR), Channel::STORE, Buyer::of('Awa', '+221770000000'), $this->items($shop), $method)->id;
    }

    private function checkout(string $shop): string
    {
        $checkout = new Checkout($this->orders, $this->profiles, new LineBuilder($this->variants), $this->numbers, $this->customers(), $this->events, $this->clock, $this->uow);

        return $checkout($shop, Channel::WEB, Buyer::of('Moussa', '+221771111111', 'M@x.io'), $this->items($shop), DeliveryAddress::of('Rue 12', 'Dakar', 'sn', 'blue gate'), DeliveryOption::STANDARD, 'call me')->id;
    }

    private function customers(): Customers
    {
        return new Customers(new DbalCustomerRepository($this->connection), $this->events, $this->clock, $this->uow);
    }

    private function settlement(): Settlement
    {
        return new Settlement($this->numbers, $this->customers(), $this->clock);
    }

    private function manage(): ManageOrders
    {
        return new ManageOrders($this->orders, $this->profiles, $this->events, $this->clock, $this->uow);
    }

    private function manual(): ManualPayment
    {
        return new ManualPayment($this->orders, $this->profiles, $this->settlement(), $this->events, $this->uow);
    }

    public function testAShopSaleRoundTripsPaidWithItsNumbersAndTheEventsInTheOutbox(): void
    {
        $this->know(self::SHOP_A);
        $id = $this->record(self::SHOP_A, PaymentMethod::MOBILE_MONEY);
        $order = $this->manage()->get($this->actor(self::SHOP_A), $id);
        self::assertSame([OrderStatus::PAID, 'C-000001', '2026-000001', 31500, PaymentMethod::MOBILE_MONEY], [$order->status(), $order->number, $order->receiptNumber(), $order->total()->amount, $order->method()]);
        self::assertSame(['Wax - Bleu', 3], [$order->lines[0]->label, $order->lines[1]->quantity]);

        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(['sales.customer.changed.v1', 'sales.order.created.v1', 'sales.order.paid.v1'], $this->connection->fetchFirstColumn('SELECT routing_key FROM outbox ORDER BY routing_key'));
    }

    public function testNumbersAreGapFreePerShopAndReceiptsPerYear(): void
    {
        $this->know(self::SHOP_A);
        $this->know(self::SHOP_B);
        $this->record(self::SHOP_A);
        $this->record(self::SHOP_A);
        $b = $this->manage()->get($this->actor(self::SHOP_B), $this->record(self::SHOP_B));
        $last = $this->manage()->list($this->actor(self::SHOP_A))[0];
        self::assertSame(['C-000001', 'C-000002', '2026-000002'], [$b->number, $last->number, $last->receiptNumber()]);
        $this->clock = new FixedClock(new \DateTimeImmutable('2027-01-02T10:00:00+00:00'));
        $newYear = $this->manage()->get($this->actor(self::SHOP_A), (function (): string {
            $record = new RecordShopSale($this->orders, $this->profiles, new LineBuilder($this->variants), $this->numbers, $this->customers(), $this->settlement(), $this->events, $this->clock, $this->uow);

            return $record($this->actor(self::SHOP_A, Role::VENDOR), Channel::STORE, Buyer::of('Awa', '+221770000000'), $this->items(), PaymentMethod::CASH)->id;
        })());
        self::assertSame(['C-000003', '2027-000001'], [$newYear->number, $newYear->receiptNumber()]);
    }

    public function testACheckoutKeepsTheDeliveryBuyerAndItsPublicLinkWorksWithoutAShop(): void
    {
        $this->know(self::SHOP_A);
        $this->uow->transactional(self::SHOP_A, fn () => null);
        (new Settings($this->profiles, $this->uow))->update($this->actor(self::SHOP_A), 1800, 1000, null, null, 'https://paypal.me/awa', null);
        $id = $this->checkout(self::SHOP_A);
        $order = $this->manage()->get($this->actor(self::SHOP_A), $id);
        self::assertSame([OrderStatus::CREATED, 32500, 1000, 'blue gate', 'm@x.io'], [$order->status(), $order->total()->amount, $order->deliveryFee?->amount, $order->delivery?->landmark, $order->buyer->email]);

        $viaLink = $this->manage()->viewPublic($order->token);
        self::assertSame($id, $viaLink->id);
        $this->expectException(NotFound::class);
        $this->manage()->viewPublic('not-a-token');
    }

    public function testManualPaymentThenShipThenRefundArePersisted(): void
    {
        $this->know(self::SHOP_A);
        (new Settings($this->profiles, $this->uow))->update($this->actor(self::SHOP_A), 0, 0, null, null, 'https://paypal.me/awa', null);
        $id = $this->checkout(self::SHOP_A);
        $token = $this->manage()->get($this->actor(self::SHOP_A), $id)->token;
        $started = $this->manual()->start($token, PaymentMethod::PAYPAL);
        self::assertSame('C-000001', $started['instructions']['reference']);

        $this->manual()->confirm($this->actor(self::SHOP_A), $id);
        $this->manage()->ship($this->actor(self::SHOP_A, Role::VENDOR), $id, 'DHL', 'X1', 'https://dhl.example/X1');
        $this->manage()->refund($this->actor(self::SHOP_A), $id, 'returned');
        $order = $this->manage()->get($this->actor(self::SHOP_A), $id);
        self::assertSame([OrderStatus::REFUNDED, 'DHL', 'returned', 5], [$order->status(), $order->carrier(), $order->refundReason(), $order->version()]);
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(
            ['sales.customer.changed.v1', 'sales.order.created.v1', 'sales.order.paid.v1', 'sales.order.refunded.v1', 'sales.order.shipped.v1'],
            $this->connection->fetchFirstColumn('SELECT routing_key FROM outbox ORDER BY routing_key'),
        );
    }

    public function testAnOrderIsPaidOnceEvenIfConfirmedTwice(): void
    {
        $this->know(self::SHOP_A);
        (new Settings($this->profiles, $this->uow))->update($this->actor(self::SHOP_A), 0, 0, null, null, 'https://paypal.me/awa', null);
        $id = $this->checkout(self::SHOP_A);
        $this->manual()->start($this->manage()->get($this->actor(self::SHOP_A), $id)->token, PaymentMethod::PAYPAL);
        $this->manual()->confirm($this->actor(self::SHOP_A), $id);
        try {
            $this->manual()->confirm($this->actor(self::SHOP_A), $id);
            self::fail('expected InvalidOrderState');
        } catch (InvalidOrderState) {
        }
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM outbox WHERE routing_key = 'sales.order.paid.v1'"));
    }

    public function testRowLevelSecurityKeepsShopsApart(): void
    {
        $this->know(self::SHOP_A);
        $id = $this->record(self::SHOP_A);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM orders'), 'no scope: nothing visible');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM shop_profiles'));
        self::assertSame([], $this->manage()->list($this->actor(self::SHOP_B)));
        $this->expectException(NotFound::class);
        $this->manage()->get($this->actor(self::SHOP_B), $id);
    }

    public function testAnUnknownVariantRollsTheWholeSaleBackAndTheNumberToo(): void
    {
        $this->know(self::SHOP_A);
        try {
            $record = new RecordShopSale($this->orders, $this->profiles, new LineBuilder($this->variants), $this->numbers, $this->customers(), $this->settlement(), $this->events, $this->clock, $this->uow);
            $record($this->actor(self::SHOP_A, Role::VENDOR), Channel::STORE, Buyer::of('Awa', '+221770000000'), [['variant_id' => self::V1, 'quantity' => 1], ['variant_id' => '0192e3a0-0000-7000-8000-0000000000ff', 'quantity' => 1]], PaymentMethod::CASH);
            self::fail('expected NotFound');
        } catch (NotFound) {
        }
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame([0, 0], [(int) $this->connection->fetchOne('SELECT count(*) FROM orders'), (int) $this->connection->fetchOne('SELECT count(*) FROM counters')]);
        self::assertSame('C-000001', $this->manage()->get($this->actor(self::SHOP_A), $this->record(self::SHOP_A))->number, 'no gap after a failure');
    }

    public function testSettingsAreKeptWhenAccountResendsTheShop(): void
    {
        $this->know(self::SHOP_A);
        (new Settings($this->profiles, $this->uow))->update($this->actor(self::SHOP_A), 1800, 500, 10000, 2000, 'a@b.co', ['holder' => 'Awa', 'account' => 'fr76 3000 6000', 'bic' => 'agrifrpp']);
        $this->uow->transactional(self::SHOP_A, fn () => (new OnShopCreated($this->profiles))(['data' => ['shop_id' => self::SHOP_A, 'name' => 'Renamed', 'currency' => 'XOF']]));
        $profile = (new Settings($this->profiles, $this->uow))->get($this->actor(self::SHOP_A, Role::VENDOR));
        self::assertSame(['Renamed', 1800, 500, 10000, 2000, 'a@b.co', 'FR7630006000', 'AGRIFRPP'], [$profile->name, $profile->taxBp, $profile->deliveryFee, $profile->freeDeliveryFrom, $profile->expressFee, $profile->paypal, $profile->bank['account'] ?? null, $profile->bank['bic'] ?? null]);
    }

    private function reviews(): Reviews
    {
        return new Reviews(new DbalReviewRepository($this->connection), $this->orders, $this->clock, $this->uow);
    }

    public function testTheCustomerBookIsFedByOrdersAndCountsOnlyPaidOnes(): void
    {
        $this->know(self::SHOP_A);
        $this->record(self::SHOP_A); // Awa pays 31500 cash
        $this->record(self::SHOP_A); // and again
        $unpaid = $this->checkout(self::SHOP_A); // Moussa, not paid yet
        $customers = $this->customers();
        $owner = $this->actor(self::SHOP_A);
        $awa = $customers->list($owner, 'awa')[0];
        self::assertSame(['+221770000000', 2, 63000], [$awa->phone, $awa->ordersCount, $awa->totalSpent?->amount]);
        $moussa = $customers->list($owner, '221771')[0];
        self::assertSame([0, 'm@x.io'], [$moussa->ordersCount, $moussa->email]);
        self::assertSame($moussa->id, $this->manage()->get($owner, $unpaid)->customerId);
        self::assertCount(2, $this->manage()->list($owner, null, null, $awa->id));

        $this->expectException(AlreadyExists::class);
        $customers->create($owner, '+221 77 000 00 00', 'Duplicate', null, [], null);
    }

    public function testTheSamePhoneNumberIsAnotherCustomerInAnotherShopAndShopsNeverSeeEachOther(): void
    {
        $this->know(self::SHOP_A);
        $this->know(self::SHOP_B);
        $this->record(self::SHOP_A);
        $this->record(self::SHOP_B);
        $a = $this->customers()->list($this->actor(self::SHOP_A), null);
        $b = $this->customers()->list($this->actor(self::SHOP_B), null);
        self::assertSame([1, 1], [count($a), count($b)]);
        self::assertNotSame($a[0]->id, $b[0]->id);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM customers'), 'no scope: nothing visible');
        $this->expectException(NotFound::class);
        $this->customers()->get($this->actor(self::SHOP_B), $a[0]->id);
    }

    public function testAnEmailIsHeldByOneCustomerOfAShop(): void
    {
        $this->know(self::SHOP_A);
        $owner = $this->actor(self::SHOP_A);
        $this->customers()->create($owner, '+221780000001', 'Fatou', 'f@x.io', [], null);
        // an order whose buyer gives an email somebody else holds still goes through, without taking it
        $this->checkout(self::SHOP_A); // Moussa m@x.io
        $second = $this->customers()->create($owner, '+221780000002', 'Ali', null, [], null);
        $this->expectException(AlreadyExists::class);
        $this->customers()->update($owner, $second->id, $second->version, 'Ali', 'F@x.io', [], null);
    }

    public function testReviewsArePersistedOnePerOrderAndProductAndSummarisedWithoutTheHiddenOnes(): void
    {
        $this->know(self::SHOP_A);
        $id = $this->record(self::SHOP_A);
        $order = $this->manage()->get($this->actor(self::SHOP_A), $id);
        $product = $order->lines[0]->productId ?? '';
        self::assertSame('0192e3a0-0000-7000-8000-0000000000d1', $product);

        $first = $this->reviews()->write($order->token, $product, 4, 'Beau tissu');
        $again = $this->reviews()->write($order->token, $product, 5, null);
        self::assertSame([$first->id, 5, null], [$again->id, $again->rating, $again->comment]);
        $this->reviews()->write($order->token, '', 3, 'Livraison rapide');
        self::assertCount(2, $this->reviews()->ofOrder($order->token));

        $public = $this->reviews()->publicOf(self::SHOP_A, $product);
        self::assertSame([1, 5.0], [$public['count'], $public['average']]);
        $this->reviews()->hide($this->actor(self::SHOP_A), $first->id, true);
        self::assertSame([0, null, []], array_values(array_map(static fn ($v) => $v, $this->reviews()->publicOf(self::SHOP_A, $product))));
        self::assertCount(2, $this->reviews()->list($this->actor(self::SHOP_A, Role::VENDOR), null));
        self::assertSame([], $this->reviews()->list($this->actor(self::SHOP_B), null));
    }

    public function testAnUnpaidOrderCannotBeReviewed(): void
    {
        $this->know(self::SHOP_A);
        $token = $this->manage()->get($this->actor(self::SHOP_A), $this->checkout(self::SHOP_A))->token;
        $this->expectException(InvalidOrderState::class);
        $this->reviews()->write($token, '0192e3a0-0000-7000-8000-0000000000d1', 5, null);
    }

    private function expenses(): Expenses
    {
        return new Expenses(new DbalExpenseRepository($this->connection), $this->profiles, $this->clock, $this->uow);
    }

    private function analytics(): Analytics
    {
        return new Analytics($this->orders, new DbalExpenseRepository($this->connection), $this->profiles, $this->variants, new DbalCustomerRepository($this->connection), $this->clock, $this->uow);
    }

    public function testChargesArePersistedPerShopAndOnlyTheOwnerHandlesThem(): void
    {
        $this->know(self::SHOP_A);
        $this->know(self::SHOP_B);
        $owner = $this->actor(self::SHOP_A);
        $rent = $this->expenses()->record($owner, new \DateTimeImmutable('2026-12-01'), ExpenseCategory::RENT, 'Loyer', 50000);
        $this->expenses()->record($owner, new \DateTimeImmutable('2026-11-30'), ExpenseCategory::OTHER, '', 700);
        self::assertSame(['other', 'rent'], array_map(static fn ($e) => $e->category->value, $this->expenses()->list($owner, new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-12-31'))));
        self::assertCount(1, $this->expenses()->list($owner, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-01')), 'both days are included');
        self::assertSame([], $this->expenses()->list($this->actor(self::SHOP_B), new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31')));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM expenses'), 'no scope: nothing visible');
        try {
            $this->expenses()->delete($this->actor(self::SHOP_B), $rent->id);
            self::fail('another shop cannot delete it');
        } catch (NotFound) {
        }
        try {
            $this->expenses()->record($this->actor(self::SHOP_A, Role::VENDOR), new \DateTimeImmutable('2026-12-01'), ExpenseCategory::RENT, '', 1);
            self::fail('a seller cannot');
        } catch (PermissionDenied) {
        }
        $this->expenses()->delete($owner, $rent->id);
        self::assertCount(1, $this->expenses()->list($owner, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31')));
    }

    public function testAnalyticsAddUpWhatWasPaidAndLeaveOutRefundsAndUnpaidOrders(): void
    {
        $this->know(self::SHOP_A);
        $this->record(self::SHOP_A); // 31500 paid
        $refunded = $this->record(self::SHOP_A);
        $this->manage()->refund($this->actor(self::SHOP_A), $refunded, 'returned');
        $this->checkout(self::SHOP_A); // unpaid
        $this->expenses()->record($this->actor(self::SHOP_A), new \DateTimeImmutable('2026-12-02'), ExpenseCategory::SALARIES, 'Aide', 10000);

        $owner = $this->actor(self::SHOP_A);
        $a = $this->analytics()->overview($owner, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'));
        self::assertSame([31500, 1, ['store']], [$a['revenue']['amount'], $a['orders'], array_column($a['channels'], 'channel')]);
        self::assertSame(['Wax', 5, 31500], [$a['top'][0]['name'], $a['top'][0]['units'], $a['top'][0]['revenue']['amount']]);

        $m = $this->analytics()->monthly($owner, 2);
        self::assertSame(['2026-11', '2026-12'], array_column($m['months'], 'month'));
        $dec = $m['months'][1];
        self::assertSame([31500, 10000, 21500, 1, 0], [$dec['revenue']['amount'], $dec['charges']['amount'], $dec['result']['amount'], $dec['carts'], $dec['carts_paid']]);

        $z = $this->analytics()->zones($owner, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'));
        self::assertSame(['Awa', 31500], [$z['top_customers'][0]['name'], $z['top_customers'][0]['spent']['amount']]);
        $this->know(self::SHOP_B);
        self::assertSame(0, $this->analytics()->overview($this->actor(self::SHOP_B), new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'))['orders']);
    }

    private function subscribe(string $shop, array $data, int $version = 0): void
    {
        $this->uow->transactional($shop, fn () => (new OnSubscriptionChanged($this->profiles))(['aggregateversion' => $version, 'data' => ['shop_id' => $shop] + $data]));
    }

    public function testTheSubscriptionKeepsProviderAccountsAndPlanAndIgnoresALateEvent(): void
    {
        $this->know(self::SHOP_A);
        $before = $this->uow->transactional(self::SHOP_A, fn () => $this->profiles->get(self::SHOP_A));
        self::assertNull($before?->features, 'the plan is not known yet');
        $this->subscribe(self::SHOP_A, ['stripe_account_id' => 'acct_1', 'spi_merchant_id' => 'spi-1', 'features' => ['analytics'], 'status' => 'active'], 3);
        $this->subscribe(self::SHOP_A, ['features' => [], 'status' => 'suspended'], 2); // arrived late
        $p = $this->uow->transactional(self::SHOP_A, fn () => $this->profiles->get(self::SHOP_A));
        self::assertSame(['acct_1', 'spi-1', null, ['analytics'], false, 3], [$p?->stripeAccountId, $p?->spiMerchantId, $p?->paypalMerchantId, $p?->features, $p?->blocked, $p?->subscriptionVersion]);
        $this->subscribe(self::SHOP_A, ['stripe_account_id' => 'acct_1', 'features' => ['analytics'], 'status' => 'suspended'], 4); // each event is the whole state
        self::assertTrue($this->uow->transactional(self::SHOP_A, fn () => $this->profiles->get(self::SHOP_A))?->blocked);
        // the selling settings survive
        (new Settings($this->profiles, $this->uow))->update($this->actor(self::SHOP_A), 1800, 1000, null, null, null, null);
        self::assertSame('acct_1', $this->uow->transactional(self::SHOP_A, fn () => $this->profiles->get(self::SHOP_A))?->stripeAccountId);
    }

    public function testACardPaymentIsStoredConfirmedOnceByTheWebhookAndPaysTheOrder(): void
    {
        $this->know(self::SHOP_A);
        $this->subscribe(self::SHOP_A, ['stripe_account_id' => 'acct_1']);
        $gateway = new FakePaymentGateway();
        $payments = new DbalPaymentRepository($this->connection);
        $online = new OnlinePayment($this->orders, $payments, $this->profiles, $gateway, new PaymentMethods($gateway), $this->clock, $this->uow);
        $confirm = new ConfirmPayment($payments, $this->orders, $this->customers(), $this->settlement(), $this->events, $this->clock, $this->uow);
        $webhook = new HandleStripeEvent($payments, $this->profiles, $confirm, $this->uow);

        $id = $this->checkout(self::SHOP_A);
        $token = $this->manage()->get($this->actor(self::SHOP_A), $id)->token;
        $payment = $online->start($token, PaymentMethod::CARD);
        self::assertSame($payment->id, $online->start($token, PaymentMethod::CARD)->id, 'same pending checkout');
        self::assertSame(['card'], $online->overview($token)['methods']);
        $event = ['type' => 'checkout.session.completed', 'account' => 'acct_1', 'data' => ['object' => [
            'id' => 'cs_test_'.$payment->id, 'payment_status' => 'paid', 'amount_total' => $payment->amount->amount, 'currency' => 'xof',
            'metadata' => ['payment_id' => $payment->id, 'shop_id' => self::SHOP_A],
            'customer_details' => ['email' => 'payer@x.io', 'address' => ['country' => 'SN', 'city' => 'Thies']],
        ]]];

        self::assertSame('confirmed', $webhook($event));
        self::assertSame('already', $webhook($event));
        $order = $this->manage()->get($this->actor(self::SHOP_A), $id);
        self::assertSame([OrderStatus::PAID, PaymentMethod::CARD, '2026-000001'], [$order->status(), $order->method(), $order->receiptNumber()]);
        $customer = $this->customers()->list($this->actor(self::SHOP_A), 'Moussa')[0];
        self::assertSame([1, 'SN', 'Dakar', 'm@x.io'], [$customer->ordersCount, $customer->country, $customer->city, $customer->email], 'the delivery address came first: the payer\'s place only fills what is unknown');
        $stored = $this->uow->transactional(self::SHOP_A, fn () => $payments->forOrder(self::SHOP_A, $id));
        self::assertSame([PaymentStatus::CONFIRMED, 2], [$stored[0]->status(), $stored[0]->version()]);

        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM outbox WHERE routing_key = 'sales.order.paid.v1'"));
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'off', false)");
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM payments'), 'no scope: nothing visible');
        self::assertSame([], $this->uow->transactional(self::SHOP_B, fn () => $payments->forOrder(self::SHOP_B, $id)));
    }
}
