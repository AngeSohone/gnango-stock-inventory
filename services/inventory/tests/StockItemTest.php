<?php

declare(strict_types=1);

namespace Gnango\Inventory\Tests;

use Gnango\Inventory\Domain\InsufficientStock;
use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockItem;
use PHPUnit\Framework\TestCase;

final class StockItemTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
    }

    private function item(int $min = 0): StockItem
    {
        return StockItem::open(self::SHOP, '0192e3a0-0000-7000-8000-0000000000b1', '0192e3a0-0000-7000-8000-0000000000c1', 'Wax - Bleu', $min);
    }

    public function testASupplyRaisesTheLevelAndWritesAJournalLineAndAnEvent(): void
    {
        $item = $this->item();
        $movement = $item->apply(10, MovementReason::SUPPLY, $this->now);
        self::assertSame([10, 10, 2], [$item->onHand(), $movement->onHandAfter, $item->version()]);
        $events = $item->pullEvents();
        self::assertCount(1, $events);
        self::assertSame('inventory.stock.changed.v1', $events[0]->type());
        self::assertSame(10, $events[0]->data()['available']);
    }

    public function testTheLevelNeverGoesBelowZero(): void
    {
        $item = $this->item();
        $item->apply(3, MovementReason::SUPPLY, $this->now);
        try {
            $item->apply(-4, MovementReason::LOSS, $this->now);
            self::fail('expected InsufficientStock');
        } catch (InsufficientStock $e) {
            self::assertSame([422, ['available' => 3, 'requested' => 4]], [$e->status(), $e->details()]);
        }
        self::assertSame(3, $item->onHand());
    }

    public function testASaleMayTakeTheLevelBelowZeroButNotAManualRemoval(): void
    {
        $item = $this->item();
        $item->apply(1, MovementReason::SUPPLY, $this->now);
        $movement = $item->apply(-3, MovementReason::SALE, $this->now, reference: 'order-1', allowNegative: true);
        self::assertSame([-2, -2, 'order-1'], [$item->onHand(), $movement->onHandAfter, $movement->reference]);
        $this->expectException(InsufficientStock::class);
        $item->apply(-1, MovementReason::ADJUSTMENT, $this->now);
    }

    public function testASaleMustDecreaseAndCannotBeEnteredByHand(): void
    {
        try {
            $this->item()->apply(1, MovementReason::SALE, $this->now);
            self::fail('expected InvalidValue');
        } catch (InventoryError) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(InventoryError::class);
        MovementReason::manual('sale');
    }

    public function testTheSignOfAMovementMatchesItsReason(): void
    {
        foreach ([[0, MovementReason::ADJUSTMENT], [5, MovementReason::LOSS], [-1, MovementReason::SUPPLY], [-1, MovementReason::OPENING]] as [$qty, $reason]) {
            try {
                $this->item()->apply($qty, $reason, $this->now);
                self::fail("{$reason->value} {$qty} should be refused");
            } catch (InventoryError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLowStockIsFlaggedAtOrBelowTheMinimum(): void
    {
        $item = $this->item(5);
        $item->apply(8, MovementReason::SUPPLY, $this->now);
        self::assertFalse($item->isLow());
        $item->apply(-3, MovementReason::ADJUSTMENT, $this->now);
        self::assertTrue($item->isLow());
        self::assertFalse($this->item(0)->isLow(), 'no minimum, never low');
    }
}
