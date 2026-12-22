<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\Reservation;
use Gnango\Inventory\Domain\ReservationStatus;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Holding units for an order being paid, then selling them (confirm) or giving them back (release). */
final readonly class Reservations
{
    public function __construct(private ReservationDesk $desk, private ReservationRepository $reservations, private UnitOfWork $unitOfWork)
    {
    }

    /**
     * @param array<string, int> $quantities variant id => quantity
     */
    public function reserve(Actor $actor, string $reference, array $quantities, ?string $locationId = null, int $holdMinutes = 30): Reservation
    {
        $actor->require(Permission::STOCK_RESERVE);
        $shop = $actor->shop();
        if ($holdMinutes < 1 || $holdMinutes > 10080) {
            throw new InventoryError('a reservation lasts 1 minute to 7 days', 'INVALID_TTL', 'hold_minutes');
        }

        return $this->unitOfWork->transactional($shop, function () use ($shop, $reference, $quantities, $locationId, $holdMinutes): Reservation {
            $reservation = $this->desk->hold($shop, $reference, $quantities, $locationId, new \DateInterval("PT{$holdMinutes}M"));
            if ($reservation->status() === ReservationStatus::REFUSED) {
                // the refusal is the order handler's record; to an API caller it is an error, and the attempt is not kept
                throw new \Gnango\Inventory\Domain\InsufficientStock(0, 0, 'not enough stock for this reservation');
            }

            return $reservation;
        });
    }

    public function confirm(Actor $actor, string $id): Reservation
    {
        $actor->require(Permission::STOCK_RESERVE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $id): Reservation {
            $reservation = $this->reservations->get($shop, $id, lock: true) ?? throw new NotFound('reservation not found');
            $this->desk->confirm($reservation, $actor->userId);

            return $reservation;
        });
    }

    public function release(Actor $actor, string $id): Reservation
    {
        $actor->require(Permission::STOCK_RESERVE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id): Reservation {
            $reservation = $this->reservations->get($shop, $id, lock: true) ?? throw new NotFound('reservation not found');
            $this->desk->release($reservation);

            return $reservation;
        });
    }

    public function get(Actor $actor, string $id): Reservation
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): Reservation => $this->reservations->get($shop, $id) ?? throw new NotFound('reservation not found'));
    }
}
