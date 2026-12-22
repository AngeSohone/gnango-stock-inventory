<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

/** Units held for one order (`reference`, the order id) until it is paid, cancelled or expires. */
final class Reservation extends AggregateRoot
{
    public const MAX_LINES = 500;

    /** @param list<ReservationLine> $lines */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $reference,
        public readonly array $lines,
        public readonly \DateTimeImmutable $createdAt,
        private \DateTimeImmutable $expiresAt,
        private ReservationStatus $status,
        private int $version,
    ) {
    }

    /** @param list<ReservationLine> $lines */
    public static function hold(string $shopId, string $reference, array $lines, \DateTimeImmutable $now, \DateInterval $ttl): self
    {
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 100) {
            throw new InventoryError('a reservation needs its order reference', 'INVALID_REFERENCE', 'reference');
        }
        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw new InventoryError('reserve 1 to 500 lines', 'LINES_REQUIRED', 'lines');
        }
        foreach ($lines as $line) {
            if ($line->quantity <= 0) {
                throw new InventoryError('quantities must be positive', 'INVALID_QUANTITY', 'lines');
            }
        }
        $expires = $now->add($ttl);
        if ($expires < $now->modify('+1 minute') || $expires > $now->modify('+7 days')) {
            throw new InventoryError('a reservation lasts 1 minute to 7 days', 'INVALID_TTL');
        }
        $reservation = new self(Ids::new(), $shopId, $reference, $lines, $now, $expires, ReservationStatus::ACTIVE, 1);
        $reservation->record(new InventoryEvent(InventoryEvent::RESERVATION_HELD, $reservation->id, $shopId, [
            'reference' => $reference,
            'expires_at' => $expires->format(\DATE_ATOM),
            'lines' => array_map(static fn (ReservationLine $l): array => ['variant_id' => $l->variantId, 'quantity' => $l->quantity], $lines),
        ]));

        return $reservation;
    }

    /**
     * Kept (refused) so a replayed order gets the same answer and the refusal is traced.
     *
     * @param list<ReservationLine> $lines
     * @param list<Shortage>        $shortages
     */
    public static function refuse(string $shopId, string $reference, array $lines, \DateTimeImmutable $now, array $shortages): self
    {
        $reservation = new self(Ids::new(), $shopId, mb_substr(trim($reference), 0, 100), $lines, $now, $now, ReservationStatus::REFUSED, 1);
        $reservation->record(new InventoryEvent(InventoryEvent::RESERVATION_REFUSED, $reservation->id, $shopId, [
            'reference' => $reservation->reference,
            'shortages' => array_map(static fn (Shortage $s): array => ['variant_id' => $s->variantId, 'requested' => $s->requested, 'available' => $s->available], $shortages),
        ]));

        return $reservation;
    }

    /** @param list<ReservationLine> $lines */
    public static function restore(string $id, string $shopId, string $reference, array $lines, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt, ReservationStatus $status, int $version): self
    {
        return new self($id, $shopId, $reference, $lines, $createdAt, $expiresAt, $status, $version);
    }

    public function status(): ReservationStatus
    {
        return $this->status;
    }

    public function expiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function isActive(): bool
    {
        return $this->status === ReservationStatus::ACTIVE;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->isActive() && $now >= $this->expiresAt;
    }

    public function confirm(\DateTimeImmutable $now): void
    {
        if ($this->isExpired($now)) {
            throw new InventoryError('the reservation expired: reserve again', 'INVALID_RESERVATION_STATE');
        }
        $this->close(ReservationStatus::CONFIRMED);
    }

    /** The order was paid (even after the deadline, if the worker has not expired it yet): a sale. */
    public function settle(): void
    {
        $this->close(ReservationStatus::CONFIRMED);
    }

    public function release(): void
    {
        $this->close(ReservationStatus::RELEASED);
    }

    /** The customer pays by transfer: the units wait longer (never shorter). */
    public function extend(\DateTimeImmutable $until): void
    {
        if ($this->isActive() && $until > $this->expiresAt) {
            $this->expiresAt = $until;
            ++$this->version;
        }
    }

    public function expire(\DateTimeImmutable $now): void
    {
        if (!$this->isExpired($now)) {
            throw new InventoryError('the reservation has not expired', 'INVALID_RESERVATION_STATE');
        }
        $this->close(ReservationStatus::EXPIRED);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status->value,
            'lines' => array_map(static fn (ReservationLine $l): array => ['variant_id' => $l->variantId, 'location_id' => $l->locationId, 'quantity' => $l->quantity], $this->lines),
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'expires_at' => $this->expiresAt->format(\DATE_ATOM),
            'version' => $this->version,
        ];
    }

    private function close(ReservationStatus $to): void
    {
        if ($this->status !== ReservationStatus::ACTIVE) {
            throw new InventoryError("the reservation is already {$this->status->value}", 'INVALID_RESERVATION_STATE');
        }
        $this->status = $to;
        ++$this->version;
    }
}
