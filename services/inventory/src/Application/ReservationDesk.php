<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\InsufficientStock;
use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\Reservation;
use Gnango\Inventory\Domain\ReservationLine;
use Gnango\Inventory\Domain\ReservationStatus;
use Gnango\Inventory\Domain\Shortage;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Event\EventBus;

/**
 * What holding, selling and giving back reserved units means. It opens no transaction: callers (the API use cases and the
 * order event handlers, which already run in one transaction per delivery) provide it.
 */
final readonly class ReservationDesk
{
    public function __construct(
        private ReservationRepository $reservations,
        private StockRepository $stock,
        private Warehouse $warehouse,
        private EventBus $events,
        private Clock $clock,
    ) {
    }

    /**
     * All or nothing: every line is held, or none (a refused reservation is kept as the trace). Idempotent on the reference: a
     * second call for the same order gets the first answer.
     *
     * @param array<string, int> $quantities variant id => quantity
     */
    public function hold(string $shop, string $reference, array $quantities, ?string $locationId, \DateInterval $ttl): Reservation
    {
        $existing = $this->reservations->byReference($shop, $reference);
        if ($existing !== null) {
            return $existing;
        }
        $now = $this->clock->now();
        $location = $this->warehouse->location($shop, $locationId);
        $lines = [];
        foreach ($quantities as $variantId => $quantity) {
            $lines[] = new ReservationLine((string) $variantId, $location->id, $quantity);
        }
        usort($lines, static fn (ReservationLine $a, ReservationLine $b): int => $a->variantId <=> $b->variantId); // one lock order for everyone
        $items = [];
        $shortages = [];
        foreach ($lines as $line) {
            $item = $this->stock->item($shop, $line->variantId, $location->id, lock: true);
            if ($item === null || $line->quantity > $item->available()) {
                $shortages[] = new Shortage($line->variantId, $line->quantity, $item?->available() ?? 0);
                continue;
            }
            $items[] = [$item, $line->quantity];
        }
        if ($shortages !== []) {
            $reservation = Reservation::refuse($shop, $reference, $lines, $now, $shortages);
        } else {
            $reservation = Reservation::hold($shop, $reference, $lines, $now, $ttl);
            foreach ($items as [$item, $quantity]) {
                $item->reserve($quantity);
                $this->stock->save($item);
                $this->events->publish($item->pullEvents());
            }
        }
        $this->reservations->add($reservation);
        $this->events->publish($reservation->pullEvents());

        return $reservation;
    }

    /** The held units become a sale: they leave the stock and the hold ends. */
    public function consume(Reservation $reservation, ?string $actorId = null): void
    {
        $now = $this->clock->now();
        foreach ($reservation->lines as $line) {
            $item = $this->stock->item($reservation->shopId, $line->variantId, $line->locationId, lock: true);
            if ($item === null) {
                continue;
            }
            $item->release($line->quantity);
            $movement = $item->apply(-$line->quantity, MovementReason::SALE, $now, null, true, $reservation->reference, null, $actorId);
            $this->stock->save($item);
            $this->stock->addMovement($movement);
            $this->events->publish($item->pullEvents());
        }
    }

    /** The held units go back on sale. */
    public function giveBack(Reservation $reservation): void
    {
        foreach ($reservation->lines as $line) {
            $item = $this->stock->item($reservation->shopId, $line->variantId, $line->locationId, lock: true);
            if ($item === null) {
                continue;
            }
            $item->release($line->quantity);
            $this->stock->save($item);
            $this->events->publish($item->pullEvents());
        }
    }

    public function confirm(Reservation $reservation, ?string $actorId): void
    {
        $reservation->confirm($this->clock->now());
        $this->consume($reservation, $actorId);
        $this->reservations->update($reservation);
        $this->events->publish($reservation->pullEvents());
    }

    public function release(Reservation $reservation): void
    {
        $reservation->release();
        $this->giveBack($reservation);
        $this->reservations->update($reservation);
        $this->events->publish($reservation->pullEvents());
    }

    /** @return bool whether the reservation was expired (false: another worker or a payment got there first) */
    public function expire(Reservation $reservation): bool
    {
        if (!$reservation->isExpired($this->clock->now())) {
            return false;
        }
        $reservation->expire($this->clock->now());
        $this->giveBack($reservation);
        $this->reservations->update($reservation);
        $this->events->publish($reservation->pullEvents());

        return true;
    }

    /**
     * The order was paid. With a live hold it is settled (even past its deadline); without one the sale is recorded anyway,
     * since the goods leave: the stock may go negative and the book tells the owner to recount.
     *
     * @param array<string, int> $quantities what the order contains, used when there is no hold
     */
    public function settle(string $shop, string $reference, array $quantities): void
    {
        $reservation = $this->reservations->byReference($shop, $reference);
        if ($reservation !== null && $reservation->isActive()) {
            $reservation->settle();
            $this->consume($reservation);
            $this->reservations->update($reservation);
            $this->events->publish($reservation->pullEvents());

            return;
        }
        if ($reservation !== null && $reservation->status() === ReservationStatus::CONFIRMED) {
            return; // already sold
        }
        $location = $this->warehouse->defaultLocation($shop);
        $now = $this->clock->now();
        ksort($quantities);
        foreach ($quantities as $variantId => $quantity) {
            $item = $this->warehouse->item($shop, (string) $variantId, $location->id);
            $movement = $item->apply(-$quantity, MovementReason::SALE, $now, null, true, $reference);
            $this->stock->save($item);
            $this->stock->addMovement($movement);
            $this->events->publish($item->pullEvents());
        }
    }

    /** The order was cancelled: its hold, if still live, ends. */
    public function cancel(string $shop, string $reference): void
    {
        $reservation = $this->reservations->byReference($shop, $reference);
        if ($reservation !== null && $reservation->isActive()) {
            $this->release($reservation);
        }
    }

    public function extend(string $shop, string $reference, \DateTimeImmutable $until): void
    {
        $reservation = $this->reservations->byReference($shop, $reference);
        if ($reservation !== null && $reservation->isActive() && $until > $reservation->expiresAt()) {
            $reservation->extend($until);
            $this->reservations->update($reservation);
        }
    }

    /** @param list<Shortage> $shortages */
    public static function shortageError(array $shortages): InsufficientStock
    {
        $first = $shortages[0] ?? throw new InventoryError('no shortage', 'INTERNAL');

        return new InsufficientStock($first->available, $first->requested, 'not enough stock for '.count($shortages).' line(s)');
    }
}
