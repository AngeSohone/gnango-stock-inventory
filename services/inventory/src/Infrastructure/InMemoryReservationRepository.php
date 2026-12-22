<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\ReservationRepository;
use Gnango\Inventory\Domain\Reservation;
use Gnango\Inventory\Domain\ReservationStatus;
use Gnango\Kernel\Error\AlreadyExists;

final class InMemoryReservationRepository implements ReservationRepository
{
    /** @var array<string, Reservation> */
    private array $reservations = [];

    public function get(string $shopId, string $id, bool $lock = false): ?Reservation
    {
        $r = $this->reservations[$id] ?? null;

        return $r !== null && $r->shopId === $shopId ? $r : null;
    }

    public function byReference(string $shopId, string $reference): ?Reservation
    {
        foreach ($this->reservations as $r) {
            if ($r->shopId === $shopId && $r->reference === $reference) {
                return $r;
            }
        }

        return null;
    }

    public function add(Reservation $reservation): void
    {
        if ($this->byReference($reservation->shopId, $reservation->reference) !== null) {
            throw new AlreadyExists('this order already has a reservation', 'RESERVATION_EXISTS');
        }
        $this->reservations[$reservation->id] = $reservation;
    }

    public function update(Reservation $reservation): void
    {
        $this->reservations[$reservation->id] = $reservation;
    }

    public function expired(\DateTimeImmutable $now, int $limit): array
    {
        $due = array_values(array_filter($this->reservations, static fn (Reservation $r): bool => $r->status() === ReservationStatus::ACTIVE && $r->expiresAt() <= $now));
        usort($due, static fn (Reservation $a, Reservation $b): int => $a->expiresAt() <=> $b->expiresAt());

        return array_map(static fn (Reservation $r): array => [$r->shopId, $r->id], array_slice($due, 0, $limit));
    }
}
