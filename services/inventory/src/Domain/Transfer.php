<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

/** Goods moved from one location to another (shop <-> warehouse), at their average cost. */
final class Transfer extends AggregateRoot
{
    /** @param list<TransferLine> $lines */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $fromLocationId,
        public readonly string $toLocationId,
        public readonly array $lines,
        public readonly \DateTimeImmutable $occurredAt,
        public readonly string $by,
        public readonly ?string $note,
    ) {
    }

    /** @param list<TransferLine> $lines */
    public static function make(string $shopId, string $fromLocationId, string $toLocationId, array $lines, \DateTimeImmutable $now, string $by, ?string $note = null): self
    {
        if ($fromLocationId === $toLocationId) {
            throw new InventoryError('choose two different locations', 'SAME_LOCATION');
        }
        if ($lines === [] || count($lines) > Reservation::MAX_LINES) {
            throw new InventoryError('transfer 1 to 500 lines', 'LINES_REQUIRED', 'lines');
        }
        if (count(array_unique(array_map(static fn (TransferLine $l): string => $l->variantId, $lines))) !== count($lines)) {
            throw new InventoryError('each product variant may appear only once', 'DUPLICATE_LINE', 'lines');
        }
        foreach ($lines as $line) {
            if ($line->quantity <= 0) {
                throw new InventoryError('quantities must be positive', 'INVALID_QUANTITY', 'lines');
            }
        }
        $clean = mb_substr(trim((string) $note), 0, 500);
        $transfer = new self(Ids::new(), $shopId, $fromLocationId, $toLocationId, $lines, $now, $by, $clean === '' ? null : $clean);
        $transfer->record(new InventoryEvent(InventoryEvent::TRANSFER_DONE, $transfer->id, $shopId, [
            'from_location_id' => $fromLocationId,
            'to_location_id' => $toLocationId,
            'lines' => array_map(static fn (TransferLine $l): array => ['variant_id' => $l->variantId, 'quantity' => $l->quantity], $lines),
        ]));

        return $transfer;
    }

    /** @param list<TransferLine> $lines */
    public static function restore(string $id, string $shopId, string $fromLocationId, string $toLocationId, array $lines, \DateTimeImmutable $occurredAt, string $by, ?string $note): self
    {
        return new self($id, $shopId, $fromLocationId, $toLocationId, $lines, $occurredAt, $by, $note);
    }

    public function reference(): string
    {
        return 'transfer:'.$this->id;
    }

    /** @return array<string, mixed> */
    public function toArray(bool $showCost): array
    {
        return [
            'id' => $this->id,
            'from_location_id' => $this->fromLocationId,
            'to_location_id' => $this->toLocationId,
            'lines' => array_map(static fn (TransferLine $l): array => ['variant_id' => $l->variantId, 'label' => $l->label, 'quantity' => $l->quantity, 'unit_cost' => $showCost ? $l->unitCost?->toArray() : null], $this->lines),
            'units' => array_sum(array_map(static fn (TransferLine $l): int => $l->quantity, $this->lines)),
            'occurred_at' => $this->occurredAt->format(\DATE_ATOM),
            'by' => $this->by,
            'note' => $this->note,
            'version' => 1,
        ];
    }
}
