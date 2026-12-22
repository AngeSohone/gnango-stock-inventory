<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\StockMovement;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Reading the stock, and the owner's manual adjustments and losses. */
final readonly class Stock
{
    public function __construct(
        private StockRepository $stock,
        private Warehouse $warehouse,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
        private IdempotencyStore $idempotency,
    ) {
    }

    /**
     * Manual adjustment or loss, under an `Idempotency-Key`: a replayed request gets the first answer and the stock moves once.
     *
     * @return array{body: array<string, mixed>, replayed: bool}
     */
    public function adjust(Actor $actor, string $variantId, int $quantity, MovementReason $reason, ?string $locationId, ?string $note, ?Money $unitCost, string $key): array
    {
        $actor->require(Permission::STOCK_ADJUST);
        $shop = $actor->shop();
        if ($reason !== MovementReason::ADJUSTMENT && $reason !== MovementReason::LOSS) {
            throw new InventoryError('manual movements are adjustments or losses', 'INVALID_REASON', 'reason');
        }

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $variantId, $quantity, $reason, $locationId, $note, $unitCost, $key): array {
            $stored = $this->idempotency->find($shop, 'inventory.adjust', $key);
            if ($stored !== null) {
                return ['body' => $stored, 'replayed' => true];
            }
            $now = $this->clock->now();
            $location = $this->warehouse->location($shop, $locationId);
            $item = $this->warehouse->item($shop, $variantId, $location->id);
            $movement = $item->apply($quantity, $reason, $now, $unitCost, $this->warehouse->allowNegative($shop), null, self::note($note), $actor->userId);
            $this->stock->save($item);
            $this->stock->addMovement($movement);
            $this->events->publish($item->pullEvents());
            $cost = $actor->can(Permission::COST_READ);
            $body = ['item' => $item->toArray($cost), 'movement' => $movement->toArray($cost)];
            $this->idempotency->remember($shop, 'inventory.adjust', $key, $body, $now);

            return ['body' => $body, 'replayed' => false];
        });
    }

    /**
     * @param ?list<string> $variantIds
     *
     * @return list<StockItem>
     */
    public function list(Actor $actor, ?string $locationId = null, bool $lowOnly = false, ?array $variantIds = null, ?string $after = null, int $limit = 50, ?string $category = null): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => $this->stock->search($shop, $locationId, $lowOnly, $variantIds, $after, Warehouse::page($limit), $category));
    }

    /** @return list<CategoryStock> the largest first */
    public function byCategory(Actor $actor, ?string $locationId = null, bool $lowOnly = false): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();
        $rows = $this->unitOfWork->transactional($shop, fn (): array => $this->stock->byCategory($shop, $locationId, $lowOnly));
        usort($rows, static fn (CategoryStock $a, CategoryStock $b): int => [-$a->onHand, (string) $a->categoryId] <=> [-$b->onHand, (string) $b->categoryId]);

        return $rows;
    }

    /** @return list<StockItem> */
    public function ofVariant(Actor $actor, string $variantId): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => $this->stock->forVariant($shop, $variantId));
    }

    /** @return list<StockMovement> newest first */
    public function movements(Actor $actor, ?string $variantId = null, ?string $after = null, int $limit = 50): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => $this->stock->movements($shop, $variantId, $after, Warehouse::page($limit)));
    }

    /** @return list<Provenance> which providers a variant came from, with quantities, dates and last landed cost */
    public function provenance(Actor $actor, string $variantId): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => $this->stock->provenance($shop, $variantId));
    }

    /**
     * Units, reserved units and cost value of the stock, per location and per category.
     *
     * @return array{units: int, reserved: int, lines: int, value: ?Money, by_location: list<LocationValue>, by_category: list<CategoryStock>}
     */
    public function valuation(Actor $actor): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();
        [$locations, $categories] = $this->unitOfWork->transactional($shop, fn (): array => [$this->stock->byLocation($shop), $this->stock->byCategory($shop, null, false)]);
        $total = null;
        foreach ($locations as $location) {
            if ($location->value !== null) {
                $total = $total === null ? $location->value : $total->plus($location->value);
            }
        }
        usort($categories, static fn (CategoryStock $a, CategoryStock $b): int => [-$a->onHand, (string) $a->categoryId] <=> [-$b->onHand, (string) $b->categoryId]);

        return [
            'units' => array_sum(array_map(static fn (LocationValue $v): int => $v->onHand, $locations)),
            'reserved' => array_sum(array_map(static fn (LocationValue $v): int => $v->reserved, $locations)),
            'lines' => array_sum(array_map(static fn (LocationValue $v): int => $v->lines, $locations)),
            'value' => $total,
            'by_location' => $locations,
            'by_category' => $categories,
        ];
    }

    private static function note(?string $note): ?string
    {
        $clean = mb_substr(trim((string) $note), 0, 500);

        return $clean === '' ? null : $clean;
    }
}
