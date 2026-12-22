<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\Reservation;

interface ReservationRepository
{
    public function get(string $shopId, string $id, bool $lock = false): ?Reservation;

    public function byReference(string $shopId, string $reference): ?Reservation;

    public function add(Reservation $reservation): void;

    public function update(Reservation $reservation): void;

    /** @return list<array{string, string}> shop id and id of the active reservations past their deadline (crosses shops: a system read) */
    public function expired(\DateTimeImmutable $now, int $limit): array;
}
