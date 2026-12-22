<?php

declare(strict_types=1);

namespace Gnango\Inventory\Tests;

use Gnango\Inventory\Domain\Cost;
use Gnango\Inventory\Domain\CountSnapshot;
use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\Reservation;
use Gnango\Inventory\Domain\ReservationLine;
use Gnango\Inventory\Domain\ReservationStatus;
use Gnango\Inventory\Domain\StockCount;
use Gnango\Inventory\Domain\Supply;
use Gnango\Inventory\Domain\SupplyLineSpec;
use Gnango\Inventory\Domain\SupplyStatus;
use Gnango\Inventory\Domain\Transfer;
use Gnango\Inventory\Domain\TransferLine;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use PHPUnit\Framework\TestCase;

final class DomainOperationsTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const V1 = '0192e3a0-0000-7000-8000-0000000000b1';
    private const V2 = '0192e3a0-0000-7000-8000-0000000000b2';
    private const LOC = '0192e3a0-0000-7000-8000-0000000000c1';
    private const LOC2 = '0192e3a0-0000-7000-8000-0000000000c2';
    private const USER = '0192e3a0-0000-7000-8000-000000000001';

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
    }

    public function testAWeightedAverageIsRoundedHalfToEvenAndRestartsFromAnEmptyStock(): void
    {
        $xof = static fn (int $a): Money => new Money($a, Currency::XOF);
        self::assertSame(150, Cost::weightedAverage(10, $xof(100), 10, $xof(200))->amount);
        self::assertSame(2, Cost::weightedAverage(1, $xof(1), 1, $xof(4))->amount, '2.5 -> 2');
        self::assertSame(4, Cost::weightedAverage(1, $xof(3), 1, $xof(4))->amount, '3.5 -> 4');
        self::assertSame(200, Cost::weightedAverage(-3, $xof(100), 5, $xof(200))->amount, 'a negative book has no value to average');
        $this->expectException(InventoryError::class);
        Cost::weightedAverage(1, $xof(1), 1, new Money(1, Currency::EUR));
    }

    public function testAllocationAlwaysAddsUpToTheAmount(): void
    {
        self::assertSame([34, 33, 33], Cost::allocate(100, [1, 1, 1]));
        self::assertSame([100, 300], Cost::allocate(400, [1000, 3000]));
        self::assertSame(100, array_sum(Cost::allocate(100, [7, 11, 13, 17])));
        self::assertSame([-34, -33, -33], Cost::allocate(-100, [1, 1, 1]));
    }

    private function supply(int $fees = 400, int $discount = 0): Supply
    {
        return Supply::create(
            self::SHOP,
            Currency::XOF,
            [new SupplyLineSpec(self::V1, 10, new Money(100, Currency::XOF), 'A'), new SupplyLineSpec(self::V2, 10, new Money(300, Currency::XOF), 'B')],
            null,
            new Money($fees, Currency::XOF),
            new Money($discount, Currency::XOF),
        );
    }

    public function testASupplySpreadsFeesAndDiscountOverItsLinesByValue(): void
    {
        $supply = $this->supply(400, 40);
        self::assertSame([4000, 4360], [$supply->subtotal(), $supply->total()]);
        $receptions = $supply->receive(self::LOC, $this->now);
        // extras 360 shared 1:3 -> 90 and 270 -> +9 and +27 per unit
        self::assertSame([109, 327], [$receptions[0]->landedUnitCost->amount, $receptions[1]->landedUnitCost->amount]);
        self::assertSame(SupplyStatus::RECEIVED, $supply->status());
        self::assertSame('inventory.supply.received.v1', $supply->pullEvents()[0]->type());
    }

    public function testASupplyIsReceivedInPartsToOneLocationAndReturnedOnlyWhatArrived(): void
    {
        $supply = $this->supply(0);
        $line = $supply->lines()[0];
        $supply->receive(self::LOC, $this->now, [$line->id => 4]);
        self::assertSame(SupplyStatus::PARTIALLY_RECEIVED, $supply->status());
        try {
            $supply->receive(self::LOC2, $this->now, [$line->id => 1]);
            self::fail('same location expected');
        } catch (InventoryError $e) {
            self::assertSame('LOCATION_MISMATCH', $e->code());
        }
        try {
            $supply->receive(self::LOC, $this->now, [$line->id => 7]);
            self::fail('too many');
        } catch (InventoryError $e) {
            self::assertSame('INVALID_RECEIVED_QUANTITY', $e->code());
        }
        $supply->returnToProvider([$line->id => 3], 'abîmé');
        self::assertSame(1, $line->returnable());
        $this->expectException(InventoryError::class);
        $supply->returnToProvider([$line->id => 2]);
    }

    public function testACancelledSupplyCannotBeReceivedNorEdited(): void
    {
        $supply = $this->supply();
        $supply->cancel();
        foreach ([fn () => $supply->receive(self::LOC, $this->now), fn () => $supply->update(null, new Money(1, Currency::XOF))] as $action) {
            try {
                $action();
                self::fail('expected InventoryError');
            } catch (InventoryError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function hold(int $minutes = 30): Reservation
    {
        return Reservation::hold(self::SHOP, 'order-1', [new ReservationLine(self::V1, self::LOC, 2)], $this->now, new \DateInterval("PT{$minutes}M"));
    }

    public function testAHoldExpiresOnlyAfterItsDeadlineAndASettledOneNeverExpires(): void
    {
        $r = $this->hold(10);
        self::assertSame('inventory.reservation.held.v1', $r->pullEvents()[0]->type());
        try {
            $r->expire($this->now->modify('+9 minutes'));
            self::fail('not due');
        } catch (InventoryError $e) {
            self::assertSame('INVALID_RESERVATION_STATE', $e->code());
        }
        $r->expire($this->now->modify('+10 minutes'));
        self::assertSame(ReservationStatus::EXPIRED, $r->status());

        $paid = $this->hold(10);
        $paid->settle(); // paid after the deadline but before the worker ran: still a sale
        self::assertSame(ReservationStatus::CONFIRMED, $paid->status());
        $this->expectException(InventoryError::class);
        $paid->release();
    }

    public function testAHoldCanBeConfirmedOnlyBeforeItsDeadlineAndExtendedNeverShortened(): void
    {
        $r = $this->hold(10);
        $until = $r->expiresAt();
        $r->extend($this->now->modify('+5 minutes'));
        self::assertEquals($until, $r->expiresAt(), 'never shorter');
        $r->extend($this->now->modify('+1 day'));
        self::assertSame(2, $r->version());
        $late = $this->hold(10);
        $this->expectException(InventoryError::class);
        $late->confirm($this->now->modify('+11 minutes'));
    }

    public function testAHoldRejectsBadInput(): void
    {
        foreach ([
            fn () => Reservation::hold(self::SHOP, '', [new ReservationLine(self::V1, self::LOC, 1)], $this->now, new \DateInterval('PT5M')),
            fn () => Reservation::hold(self::SHOP, 'o', [], $this->now, new \DateInterval('PT5M')),
            fn () => Reservation::hold(self::SHOP, 'o', [new ReservationLine(self::V1, self::LOC, 0)], $this->now, new \DateInterval('PT5M')),
            fn () => Reservation::hold(self::SHOP, 'o', [new ReservationLine(self::V1, self::LOC, 1)], $this->now, new \DateInterval('P8D')),
        ] as $make) {
            try {
                $make();
                self::fail('expected InventoryError');
            } catch (InventoryError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testACountPostsOnlyTheCountedDifferencesAndNeedsAtLeastOneCountedLine(): void
    {
        $count = StockCount::start(self::SHOP, self::LOC, [new CountSnapshot(self::V1, 'b', 10, new Money(100, Currency::XOF)), new CountSnapshot(self::V2, 'a', 4, null)], $this->now, self::USER, '  Inventaire   fin ');
        self::assertSame('Inventaire fin', $count->name);
        self::assertSame(['a', 'b'], array_map(static fn ($l): string => $l->label, $count->lines()), 'sorted by label');
        try {
            $count->validate($this->now, self::USER);
            self::fail('nothing counted');
        } catch (InventoryError $e) {
            self::assertSame('NOTHING_COUNTED', $e->code());
        }
        $count->enter([self::V1 => 7]);
        $posted = $count->validate($this->now, self::USER);
        self::assertSame([self::V1], array_map(static fn ($l): string => $l->variantId, $posted));
        self::assertSame(-3, $posted[0]->difference());
        self::assertSame('inventory.count.validated.v1', $count->pullEvents()[0]->type());
        $array = $count->toArray(true, true);
        self::assertSame([-300, 1, 1, 2], [$array['difference_value']['amount'], $array['counted_lines'], $array['differences'], $array['total_lines']]);
        self::assertNull($count->toArray(true, false)['difference_value']);
        $this->expectException(InventoryError::class);
        $count->enter([self::V1 => 1]);
    }

    public function testACountedQuantityIsBounded(): void
    {
        $count = StockCount::start(self::SHOP, self::LOC, [new CountSnapshot(self::V1, 'a', 1, null)], $this->now, self::USER);
        $this->expectException(InventoryError::class);
        $count->enter([self::V1 => -1]);
    }

    public function testATransferNeedsTwoLocationsAndDistinctPositiveLines(): void
    {
        $line = new TransferLine(self::V1, 'a', 2, new Money(5, Currency::XOF));
        $transfer = Transfer::make(self::SHOP, self::LOC, self::LOC2, [$line], $this->now, self::USER, ' réassort ');
        self::assertSame(['réassort', 2], [$transfer->note, $transfer->toArray(true)['units']]);
        self::assertSame('inventory.transfer.done.v1', $transfer->pullEvents()[0]->type());
        self::assertNull($transfer->toArray(false)['lines'][0]['unit_cost']);
        foreach ([
            fn () => Transfer::make(self::SHOP, self::LOC, self::LOC, [$line], $this->now, self::USER),
            fn () => Transfer::make(self::SHOP, self::LOC, self::LOC2, [], $this->now, self::USER),
            fn () => Transfer::make(self::SHOP, self::LOC, self::LOC2, [$line, $line], $this->now, self::USER),
            fn () => Transfer::make(self::SHOP, self::LOC, self::LOC2, [new TransferLine(self::V1, 'a', 0)], $this->now, self::USER),
        ] as $make) {
            try {
                $make();
                self::fail('expected InventoryError');
            } catch (InventoryError) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
