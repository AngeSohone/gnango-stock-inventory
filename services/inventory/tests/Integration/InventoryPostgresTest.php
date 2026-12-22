<?php

declare(strict_types=1);

namespace Gnango\Inventory\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Inventory\Application\AdjustStock;
use Gnango\Inventory\Application\DefaultLocation;
use Gnango\Inventory\Application\ListMovements;
use Gnango\Inventory\Application\ListStock;
use Gnango\Inventory\Application\OnOrderPaid;
use Gnango\Inventory\Application\OnProductCreated;
use Gnango\Inventory\Domain\InsufficientStock;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Infrastructure\DbalStockRepository;
use Gnango\Inventory\Infrastructure\DbalVariantRefRepository;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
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

    private static string $url = '';
    private Connection $connection;
    private DbalUnitOfWork $uow;
    private DbalStockRepository $stock;
    private DbalVariantRefRepository $variants;
    private FixedClock $clock;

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
        $this->connection->executeStatement('TRUNCATE stock_movements, stock_items, locations, variant_refs, outbox, inbox CASCADE');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->uow = new DbalUnitOfWork($this->connection);
        $this->stock = new DbalStockRepository($this->connection);
        $this->variants = new DbalVariantRefRepository($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function owner(string $shop): Actor
    {
        return new Actor('0192e3a0-0000-7000-8000-000000000001', $shop, Role::OWNER);
    }

    private function know(string $shop, string $variant = self::VARIANT): void
    {
        $this->uow->transactional($shop, fn () => $this->variants->save($shop, $variant, '0192e3a0-0000-7000-8000-0000000000d1', 'WAX-1', 'Wax - Bleu'));
    }

    private function adjust(string $shop, int $quantity, MovementReason $reason = MovementReason::SUPPLY, string $variant = self::VARIANT): void
    {
        (new AdjustStock($this->stock, new DefaultLocation($this->stock), $this->variants, new OutboxEventBus($this->connection, $this->clock, 'inventory'), $this->clock, $this->uow))(
            $this->owner($shop),
            $variant,
            $quantity,
            $reason,
        );
    }

    public function testStockAccumulatesAndEveryMovementIsJournaled(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 10);
        $this->adjust(self::SHOP_A, -3, MovementReason::LOSS);

        $items = (new ListStock($this->stock, $this->uow))($this->owner(self::SHOP_A));
        self::assertSame([1, 7, 3], [count($items), $items[0]->onHand(), $items[0]->version()]);
        $moves = (new ListMovements($this->stock, $this->variants, $this->uow))($this->owner(self::SHOP_A), self::VARIANT);
        self::assertSame([-3, 7, 10], [$moves[0]->quantity, $moves[0]->onHandAfter, $moves[1]->onHandAfter]);
    }

    public function testTheDefaultLocationIsCreatedOnceAndEventsGoToTheOutbox(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 5);
        $this->adjust(self::SHOP_A, 5);
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM locations WHERE is_default'));
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT count(*) FROM outbox WHERE routing_key = 'inventory.stock.changed.v1'"));
        $envelope = json_decode((string) $this->connection->fetchOne('SELECT envelope FROM outbox ORDER BY created_at, id LIMIT 1'), true);
        self::assertSame([self::SHOP_A, 'inventory', 5], [$envelope['shopid'], $envelope['source'], $envelope['data']['on_hand']]);
    }

    public function testARefusedRemovalRollsEverythingBack(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 2);
        try {
            $this->adjust(self::SHOP_A, -9, MovementReason::ADJUSTMENT);
            self::fail('expected InsufficientStock');
        } catch (InsufficientStock) {
        }
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT on_hand FROM stock_items'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM stock_movements'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM outbox'));
    }

    public function testRowLevelSecurityKeepsShopsApart(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 4);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM stock_items'), 'no scope: nothing visible');
        self::assertSame([], (new ListStock($this->stock, $this->uow))($this->owner(self::SHOP_B)));
        $this->expectException(NotFound::class);
        $this->adjust(self::SHOP_B, 1); // shop B does not know shop A's variant
    }

    public function testAManualRemovalCannotMakeTheLevelNegative(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 1);
        $this->expectException(InsufficientStock::class);
        $this->adjust(self::SHOP_A, -2, MovementReason::LOSS);
    }

    /** @return array<string, mixed> */
    private function paid(string $shop, int $quantity): array
    {
        return ['shopid' => $shop, 'data' => ['order_id' => '0192e3a0-0000-7000-8000-0000000000e1', 'lines' => [['variant_id' => self::VARIANT, 'sku' => 'WAX-1', 'quantity' => $quantity]]]];
    }

    private function orderPaid(): OnOrderPaid
    {
        return new OnOrderPaid($this->stock, $this->variants, new DefaultLocation($this->stock), new OutboxEventBus($this->connection, $this->clock, 'inventory'), $this->clock);
    }

    public function testAPaidOrderTakesItsQuantitiesOutOfTheStockAndIsJournaledWithTheOrder(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 10);
        $this->uow->transactional(self::SHOP_A, fn () => $this->orderPaid()($this->paid(self::SHOP_A, 4)));

        $item = (new ListStock($this->stock, $this->uow))($this->owner(self::SHOP_A))[0];
        self::assertSame(6, $item->onHand());
        $move = (new ListMovements($this->stock, $this->variants, $this->uow))($this->owner(self::SHOP_A), self::VARIANT)[0];
        self::assertSame([-4, MovementReason::SALE, '0192e3a0-0000-7000-8000-0000000000e1'], [$move->quantity, $move->reason, $move->reference]);
    }

    public function testASaleBeyondTheBookedStockGoesNegativeInsteadOfLosingTheSale(): void
    {
        $this->know(self::SHOP_A);
        $this->adjust(self::SHOP_A, 2);
        $this->uow->transactional(self::SHOP_A, fn () => $this->orderPaid()($this->paid(self::SHOP_A, 5)));
        $item = (new ListStock($this->stock, $this->uow))($this->owner(self::SHOP_A))[0];
        self::assertSame(-3, $item->onHand());
        self::assertTrue($item->isLow() || $item->minLevel === 0);
    }

    public function testAnOrderForAVariantNeverStockedOpensItAtANegativeLevel(): void
    {
        $this->uow->transactional(self::SHOP_A, fn () => $this->orderPaid()($this->paid(self::SHOP_A, 1)));
        $item = (new ListStock($this->stock, $this->uow))($this->owner(self::SHOP_A))[0];
        self::assertSame([-1, 'WAX-1'], [$item->onHand(), $item->label]);
    }

    public function testTheHandlerStoresVariantsFromCatalogsEventAndIsIdempotent(): void
    {
        $handler = new OnProductCreated($this->variants);
        $envelope = ['data' => ['product_id' => '0192e3a0-0000-7000-8000-0000000000d1', 'shop_id' => self::SHOP_A, 'name' => 'Wax', 'skus' => ['A'],
            'variants' => [['id' => self::VARIANT, 'sku' => 'A', 'name' => null]]]];
        $this->uow->transactional(self::SHOP_A, function () use ($handler, $envelope): void {
            $handler($envelope);
            $handler($envelope);
        });
        $ref = $this->uow->transactional(self::SHOP_A, fn () => $this->variants->find(self::SHOP_A, self::VARIANT));
        self::assertSame(['sku' => 'A', 'label' => 'Wax', 'product_id' => '0192e3a0-0000-7000-8000-0000000000d1'], $ref);
    }
}
