<?php

declare(strict_types=1);

namespace Gnango\Inventory\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Inventory\Domain\InsufficientStock;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\Reservation;
use Gnango\Inventory\Domain\ShopSettings;
use Gnango\Inventory\Domain\SupplyLineSpec;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Tests\TestDatabases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class InventoryPostgresTest extends TestCase
{
    private const SHOP_A = '0192e3a0-0000-7000-8000-0000000000a1';
    private const SHOP_B = '0192e3a0-0000-7000-8000-0000000000a2';
    private const VARIANT = '0192e3a0-0000-7000-8000-0000000000b1';
    private const VARIANT2 = '0192e3a0-0000-7000-8000-0000000000b2';
    private const PRODUCT = '0192e3a0-0000-7000-8000-0000000000d1';
    private const CATEGORY = '0192e3a0-0000-7000-8000-0000000000f1';

    private static string $url = '';
    private Connection $connection;
    private FixedClock $clock;
    private Wiring $inventory;

    public static function setUpBeforeClass(): void
    {
        if (TestDatabases::url() === null) {
            self::markTestSkipped('TEST_DATABASE_URL is not set');
        }
        self::$url = TestDatabases::create('inventory_test', dirname(__DIR__, 2).'/migrations');
    }

    public static function tearDownAfterClass(): void
    {
        TestDatabases::dropAll();
    }

    protected function setUp(): void
    {
        $this->connection = ConnectionFactory::create(self::$url);
        $this->connection->executeStatement('TRUNCATE idempotency_keys, transfers, stock_counts, reservations, supplies, shop_settings, stock_movements, stock_items, locations, variant_refs, outbox, inbox CASCADE');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->inventory = new Wiring($this->connection, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function owner(string $shop): Actor
    {
        return new Actor('0192e3a0-0000-7000-8000-000000000001', $shop, Role::OWNER);
    }

    private function know(string $shop): void
    {
        $this->inventory->uow->transactional($shop, function () use ($shop): void {
            $this->inventory->settings->save(new ShopSettings($shop, Currency::XOF));
            $this->inventory->handlers()['catalog.product.created.v1'](['data' => [
                'product_id' => self::PRODUCT, 'shop_id' => $shop, 'name' => 'Wax', 'category_id' => self::CATEGORY,
                'variants' => [
                    ['variant_id' => self::VARIANT, 'attributes' => ['c' => 'Bleu'], 'min_stock' => 4],
                    ['variant_id' => self::VARIANT2, 'title' => 'Rouge'],
                ],
            ]]);
        });
    }

    private function adjust(string $shop, int $quantity, MovementReason $reason = MovementReason::ADJUSTMENT, string $variant = self::VARIANT, ?string $key = null, ?Money $cost = null): void
    {
        $this->inventory->stock->adjust($this->owner($shop), $variant, $quantity, $reason, null, null, $cost, $key ?? bin2hex(random_bytes(6)));
    }

    private function raw(string $sql): mixed
    {
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        try {
            return $this->connection->fetchOne($sql);
        } finally {
            $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'off', false)");
        }
    }

    public function testStockAccumulatesAndEveryMovementIsJournaled(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 10);
        $this->adjust(self::SHOP_A, -3, MovementReason::LOSS);

        $items = $this->inventory->stock->list($this->owner(self::SHOP_A));
        self::assertSame([1, 7, 3, 'Wax - Bleu', self::CATEGORY], [count($items), $items[0]->onHand(), $items[0]->version(), $items[0]->label(), $items[0]->categoryId()]);
        $moves = $this->inventory->stock->movements($this->owner(self::SHOP_A), self::VARIANT);
        self::assertSame([-3, 7, 10], [$moves[0]->quantity, $moves[0]->onHandAfter, $moves[1]->onHandAfter]);
    }

    public function testTheDefaultLocationIsCreatedOnceAndEventsGoToTheOutbox(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 5);
        $this->adjust(self::SHOP_A, 5);
        self::assertSame(1, (int) $this->raw('SELECT count(*) FROM locations WHERE is_default'));
        self::assertSame(2, (int) $this->raw("SELECT count(*) FROM outbox WHERE routing_key = 'inventory.stock.changed.v1'"));
    }

    public function testARefusedRemovalRollsEverythingBackIncludingItsIdempotencyKey(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 2);
        try {
            $this->adjust(self::SHOP_A, -9, key: 'same');
            self::fail('expected InsufficientStock');
        } catch (InsufficientStock) {
        }
        self::assertSame(2, (int) $this->raw('SELECT on_hand FROM stock_items'));
        self::assertSame(1, (int) $this->raw('SELECT count(*) FROM stock_movements'));
        self::assertSame(1, (int) $this->raw('SELECT count(*) FROM idempotency_keys'), 'only the first adjustment left its key');
    }

    public function testRowLevelSecurityKeepsShopsApartOnEveryTable(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 4);
        $supply = $this->inventory->supplies->create($this->owner(self::SHOP_A), Currency::XOF, [new SupplyLineSpec(self::VARIANT, 1, Money::of(10, 'XOF'))]);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM stock_items'), 'no scope: nothing visible');
        self::assertSame([], $this->inventory->stock->list($this->owner(self::SHOP_B)));
        self::assertSame([], $this->inventory->supplies->list($this->owner(self::SHOP_B)));
        $this->expectException(\Gnango\Kernel\Error\NotFound::class);
        $this->inventory->supplies->get($this->owner(self::SHOP_B), $supply->id);
    }

    public function testEveryInventoryTableHasRowLevelSecurityForced(): void
    {
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        $tables = $this->connection->fetchFirstColumn("SELECT relname FROM pg_class WHERE relkind = 'r' AND relnamespace = 'public'::regnamespace AND relrowsecurity AND relforcerowsecurity ORDER BY 1");
        foreach (['shop_settings', 'supplies', 'reservations', 'stock_counts', 'transfers', 'idempotency_keys', 'stock_items', 'stock_movements', 'locations', 'variant_refs'] as $table) {
            self::assertContains($table, $tables);
        }
    }

    public function testASupplyIsReceivedOnceUnderItsKeyAndTheAverageCostAndProvenanceFollow(): void
    {
        $this->know(self::SHOP_A);
        $owner = $this->owner(self::SHOP_A);
        $provider = '0192e3a0-0000-7000-8000-0000000000aa';
        $supply = $this->inventory->supplies->create($owner, Currency::XOF, [new SupplyLineSpec(self::VARIANT, 10, Money::of(100, 'XOF')), new SupplyLineSpec(self::VARIANT2, 10, Money::of(300, 'XOF'))], $provider, Money::of(400, 'XOF'));
        $this->inventory->supplies->order($owner, $supply->id, 1);
        $first = $this->inventory->supplies->receive($owner, $supply->id, 'r1');
        $replay = $this->inventory->supplies->receive($owner, $supply->id, 'r1');
        self::assertSame([false, true], [$first['replayed'], $replay['replayed']]);
        self::assertEquals($first['body'], $replay['body'], 'the same answer (jsonb keeps the content, not the key order)');
        self::assertSame(10, (int) $this->raw("SELECT on_hand FROM stock_items WHERE variant_id = '".self::VARIANT."'"));

        $this->clock->advance('+1 hour');
        $this->adjust(self::SHOP_A, 10, variant: self::VARIANT, cost: Money::of(210, 'XOF'));
        $item = $this->inventory->stock->ofVariant($owner, self::VARIANT)[0];
        self::assertSame(160, $item->avgCost()?->amount, '(10 x 110 + 10 x 210) / 20');
        $prov = $this->inventory->stock->provenance($owner, self::VARIANT);
        self::assertSame([$provider, 10, 110], [$prov[0]->providerId, $prov[0]->quantityReceived, $prov[0]->lastUnitCost?->amount]);
        $months = $this->inventory->supplies->monthlySpending($owner, 3);
        self::assertSame(['2026-12', 1, 4400], [$months[0]['month'], $months[0]['supplies'], $months[0]['total']->amount]);
        $valuation = $this->inventory->stock->valuation($owner);
        self::assertSame([30, 20 * 160 + 10 * 330], [$valuation['units'], $valuation['value']?->amount]);
    }

    public function testASupplyChangedByAnotherRequestIsAVersionConflict(): void
    {
        $this->know(self::SHOP_A);
        $owner = $this->owner(self::SHOP_A);
        $supply = $this->inventory->supplies->create($owner, Currency::XOF, [new SupplyLineSpec(self::VARIANT, 1, Money::of(10, 'XOF'))]);
        $this->inventory->supplies->order($owner, $supply->id, 1);
        $this->expectException(VersionConflict::class);
        $this->inventory->supplies->cancel($owner, $supply->id, 1);
    }

    public function testAReservationHoldsThenTheWorkerGivesExpiredUnitsBack(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 5);
        $owner = $this->owner(self::SHOP_A);
        $held = $this->inventory->reservations->reserve($owner, 'order-1', [self::VARIANT => 3], null, 10);
        self::assertSame(2, $this->inventory->stock->ofVariant($owner, self::VARIANT)[0]->available());
        try {
            $this->inventory->reservations->reserve($owner, 'order-2', [self::VARIANT => 3]);
            self::fail('not enough left');
        } catch (InsufficientStock) {
        }
        self::assertSame(0, ($this->inventory->expire)());
        $this->clock->advance('+11 minutes');
        self::assertSame(1, ($this->inventory->expire)());
        self::assertSame(0, ($this->inventory->expire)(), 'once');
        self::assertSame(5, $this->inventory->stock->ofVariant($owner, self::VARIANT)[0]->available());
        self::assertSame('expired', $this->inventory->reservations->get($owner, $held->id)->status()->value);
    }

    public function testAPaidOrderConsumesItsHoldAndEvenARepeatedOrderReferenceIsOneReservation(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 5);
        $order = ['shopid' => self::SHOP_A, 'data' => ['order_id' => '0192e3a0-0000-7000-8000-0000000000e1', 'lines' => [['variant_id' => self::VARIANT, 'quantity' => 2]]]];
        $this->inventory->uow->transactional(self::SHOP_A, function () use ($order): void {
            $handlers = $this->inventory->handlers();
            $handlers['sales.order.placed.v1']($order);
            $handlers['sales.order.placed.v1']($order);
            $handlers['sales.order.paid.v1']($order);
        });
        $item = $this->inventory->stock->ofVariant($this->owner(self::SHOP_A), self::VARIANT)[0];
        self::assertSame([3, 3, 0], [$item->onHand(), $item->available(), $item->reserved()]);
        self::assertSame(1, (int) $this->raw('SELECT count(*) FROM reservations'));
        self::assertSame('confirmed', (string) $this->raw('SELECT status FROM reservations'));
    }

    public function testATransferAndACountRoundTripTheirJsonLines(): void
    {
        $this->know(self::SHOP_A);
        $owner = $this->owner(self::SHOP_A);
        $this->adjust(self::SHOP_A, 9, cost: Money::of(50, 'XOF'));
        $depot = $this->inventory->locations->create($owner, 'Dépôt');
        $default = $this->inventory->locations->list($owner)[0];
        $transfer = $this->inventory->transfers->move($owner, $default->id, $depot->id, [self::VARIANT => 4], 'réassort');
        $listed = $this->inventory->transfers->list($owner)[0];
        self::assertSame([$transfer->id, 4, 50], [$listed->id, $listed->lines[0]->quantity, $listed->lines[0]->unitCost?->amount]);

        $count = $this->inventory->counts->start($owner, $depot->id, null, 'Dépôt');
        $entered = $this->inventory->counts->enter($owner, $count->id, [self::VARIANT => 3]);
        self::assertSame(-1, $entered->lines()[0]->difference());
        $done = $this->inventory->counts->validate($owner, $count->id, $entered->version());
        self::assertSame('validated', $done->status()->value);
        self::assertSame(3, $this->inventory->stock->list($owner, $depot->id)[0]->onHand());
        $fresh = $this->inventory->counts->get($owner, $count->id);
        self::assertSame([-50], [$fresh->toArray(true, true)['difference_value']['amount']]);
    }

    public function testStockAggregatesCountNegativeAsZeroAndFilterLowAndCategory(): void
    {
        $this->know(self::SHOP_A);
        $owner = $this->owner(self::SHOP_A);
        $this->adjust(self::SHOP_A, 3, cost: Money::of(100, 'XOF'));
        $this->adjust(self::SHOP_A, 10, variant: self::VARIANT2, cost: Money::of(10, 'XOF'));
        self::assertSame([self::VARIANT], array_map(static fn ($i): string => $i->variantId, $this->inventory->stock->list($owner, lowOnly: true)));
        $rows = $this->inventory->stock->byCategory($owner);
        self::assertSame([self::CATEGORY, 2, 13, 400], [$rows[0]->categoryId, $rows[0]->lines, $rows[0]->onHand, $rows[0]->value?->amount]);
        self::assertCount(0, $this->inventory->stock->list($owner, category: 'none'));
        self::assertCount(2, $this->inventory->stock->list($owner, category: self::CATEGORY));
        $order = ['shopid' => self::SHOP_A, 'data' => ['order_id' => 'o1', 'lines' => [['variant_id' => self::VARIANT, 'quantity' => 8]]]];
        $this->inventory->uow->transactional(self::SHOP_A, fn () => $this->inventory->handlers()['sales.order.paid.v1']($order));
        $rows = $this->inventory->stock->byCategory($owner);
        self::assertSame([10, 100], [$rows[0]->onHand, $rows[0]->value?->amount], 'a negative line is worth nothing');
    }

    public function testTheHandlerStoresVariantsFromCatalogsEventAndIsIdempotent(): void
    {
        $handler = $this->inventory->handlers()['catalog.product.created.v1'];
        $event = ['data' => ['product_id' => self::PRODUCT, 'shop_id' => self::SHOP_A, 'name' => 'Wax', 'variants' => [['variant_id' => self::VARIANT, 'title' => '']]]];
        $this->inventory->uow->transactional(self::SHOP_A, function () use ($handler, $event): void {
            $handler($event);
            $handler($event);
        });
        $ref = $this->inventory->uow->transactional(self::SHOP_A, fn () => $this->inventory->variants->find(self::SHOP_A, self::VARIANT));
        self::assertSame(['Wax', true, 0], [$ref?->label, $ref?->active, $ref?->minStock]);
        self::assertInstanceOf(Reservation::class, Reservation::hold(self::SHOP_A, 'x', [new \Gnango\Inventory\Domain\ReservationLine(self::VARIANT, self::SHOP_B, 1)], $this->clock->now(), new \DateInterval('PT5M')));
    }
}
