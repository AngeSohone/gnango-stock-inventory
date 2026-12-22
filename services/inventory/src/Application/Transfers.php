<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\InsufficientStock;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\Transfer;
use Gnango\Inventory\Domain\TransferLine;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Goods moved between two locations of the shop, at their average cost. */
final readonly class Transfers
{
    public function __construct(
        private StockRepository $stock,
        private TransferRepository $transfers,
        private Warehouse $warehouse,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** @param array<string, int> $quantities variant id => quantity */
    public function move(Actor $actor, string $fromLocationId, string $toLocationId, array $quantities, ?string $note = null): Transfer
    {
        $actor->require(Permission::STOCK_TRANSFER);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $fromLocationId, $toLocationId, $quantities, $note): Transfer {
            $from = $this->warehouse->location($shop, $fromLocationId);
            $to = $this->warehouse->location($shop, $toLocationId);
            ksort($quantities); // one lock order for everyone
            $sources = [];
            $lines = [];
            foreach ($quantities as $variantId => $quantity) {
                $source = $this->stock->item($shop, (string) $variantId, $from->id, lock: true);
                if ($source === null || $quantity > $source->available()) {
                    $available = $source?->available() ?? 0;
                    throw new InsufficientStock($available, $quantity, "only {$available} available at the source for '".($source?->label() ?? (string) $variantId)."'");
                }
                $sources[(string) $variantId] = $source;
                $lines[] = new TransferLine((string) $variantId, $source->label(), $quantity, $source->avgCost());
            }
            $now = $this->clock->now();
            $transfer = Transfer::make($shop, $from->id, $to->id, $lines, $now, $actor->userId, $note);
            foreach ($lines as $line) {
                $source = $sources[$line->variantId];
                $out = $source->apply(-$line->quantity, MovementReason::TRANSFER, $now, null, false, $transfer->reference(), $transfer->note, $actor->userId);
                $this->stock->save($source);
                $this->stock->addMovement($out);
                $this->events->publish($source->pullEvents());
                $target = $this->warehouse->item($shop, $line->variantId, $to->id, $line->label);
                $in = $target->apply($line->quantity, MovementReason::TRANSFER, $now, $line->unitCost, false, $transfer->reference(), $transfer->note, $actor->userId);
                $this->stock->save($target);
                $this->stock->addMovement($in);
                $this->events->publish($target->pullEvents());
            }
            $this->transfers->add($transfer);
            $this->events->publish($transfer->pullEvents());

            return $transfer;
        });
    }

    /** @return list<Transfer> newest first */
    public function list(Actor $actor, ?string $after = null, int $limit = 20): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => $this->transfers->search($shop, $after, Warehouse::page($limit)));
    }
}
