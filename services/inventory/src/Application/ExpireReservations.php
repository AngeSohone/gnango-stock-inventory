<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Messaging\PeriodicJob;
use Gnango\Kernel\Persistence\UnitOfWork;

/** Every minute: holds past their deadline give their units back. Each one is its own transaction, so a failure blocks no other. */
final readonly class ExpireReservations implements PeriodicJob
{
    private const BATCH = 100;

    public function __construct(private ReservationRepository $reservations, private ReservationDesk $desk, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    public function intervalSeconds(): int
    {
        return 60;
    }

    public function __invoke(): int
    {
        $now = $this->clock->now();
        // the list crosses shops: a platform-level read; giving the units back is per shop
        $due = $this->unitOfWork->system(fn (): array => $this->reservations->expired($now, self::BATCH));
        $done = 0;
        foreach ($due as [$shop, $id]) {
            $done += $this->unitOfWork->transactional($shop, function () use ($shop, $id): int {
                $reservation = $this->reservations->get($shop, $id, lock: true);

                return $reservation !== null && $this->desk->expire($reservation) ? 1 : 0;
            });
        }

        return $done;
    }
}
