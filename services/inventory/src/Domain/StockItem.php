<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

/** The stock of one variant in one location: units on hand, units held for orders, and their weighted-average cost. */
final class StockItem extends AggregateRoot
{
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $variantId,
        public readonly string $locationId,
        private string $label,
        private int $onHand,
        private int $reserved,
        private ?Money $avgCost,
        private int $minLevel,
        private int $version,
        private ?string $categoryId,
    ) {
    }

    public static function open(string $shopId, string $variantId, string $locationId, string $label = '', int $minLevel = 0, ?string $categoryId = null): self
    {
        return new self(Ids::new(), $shopId, $variantId, $locationId, $label, 0, 0, null, max(0, $minLevel), 1, $categoryId);
    }

    /** Rebuilds a stored item: no validation and no event. */
    public static function restore(string $id, string $shopId, string $variantId, string $locationId, string $label, int $onHand, int $reserved, ?Money $avgCost, int $minLevel, int $version, ?string $categoryId): self
    {
        return new self($id, $shopId, $variantId, $locationId, $label, $onHand, $reserved, $avgCost, $minLevel, $version, $categoryId);
    }

    public function label(): string
    {
        return $this->label;
    }

    public function onHand(): int
    {
        return $this->onHand;
    }

    public function reserved(): int
    {
        return $this->reserved;
    }

    public function available(): int
    {
        return $this->onHand - $this->reserved;
    }

    public function avgCost(): ?Money
    {
        return $this->avgCost;
    }

    public function minLevel(): int
    {
        return $this->minLevel;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function categoryId(): ?string
    {
        return $this->categoryId;
    }

    /** At or below the minimum level (only when a minimum is set). */
    public function isLow(): bool
    {
        return $this->minLevel > 0 && $this->available() <= $this->minLevel;
    }

    /** Cost value of the units on hand (negative stock counts as none). */
    public function value(): ?Money
    {
        return $this->avgCost?->times(max($this->onHand, 0));
    }

    /**
     * Changes the level and returns the journal line. The stock never goes below zero, except when `$allowNegative` says the
     * goods have already left (a paid sale, a count): the book then tells the owner to recount.
     */
    public function apply(int $quantity, MovementReason $reason, \DateTimeImmutable $now, ?Money $unitCost = null, bool $allowNegative = false, ?string $reference = null, ?string $note = null, ?string $actorId = null, ?string $providerId = null): StockMovement
    {
        if ($quantity === 0) {
            throw new InventoryError('a stock movement cannot be zero', 'ZERO_MOVEMENT', 'quantity');
        }
        if ($reason === MovementReason::LOSS && $quantity > 0) {
            throw new InventoryError('a loss must decrease stock', 'INVALID_LOSS', 'quantity');
        }
        if ($reason === MovementReason::SUPPLY && $quantity < 0) {
            throw new InventoryError('a supply must increase stock', 'INVALID_SUPPLY_MOVEMENT', 'quantity');
        }
        if ($reason === MovementReason::SALE && $quantity > 0) {
            throw new InventoryError('a sale must decrease stock', 'INVALID_SALE', 'quantity');
        }
        if ($reason === MovementReason::OPENING && $quantity < 0) {
            throw new InventoryError('an opening stock must increase stock', 'INVALID_OPENING', 'quantity');
        }
        $after = $this->onHand + $quantity;
        if ($after < 0 && !$allowNegative) {
            throw new InsufficientStock($this->onHand, -$quantity);
        }
        $wasLow = $this->isLow();
        if ($quantity > 0 && $unitCost !== null) {
            $this->avgCost = Cost::weightedAverage($this->onHand, $this->avgCost, $quantity, $unitCost);
        }
        $this->onHand = $after;
        $this->announce($quantity, $reason->value, $reference);
        $this->checkLow($wasLow);

        return new StockMovement(Ids::new(), $this->shopId, $this->variantId, $this->locationId, $quantity, $reason, $after, $now, $unitCost, $reference, $note, $actorId, $providerId);
    }

    /** Hold units for an order being paid: they stay on hand but are no longer available. */
    public function reserve(int $quantity): void
    {
        if ($quantity <= 0) {
            throw new InventoryError('reserve a positive quantity', 'INVALID_QUANTITY', 'quantity');
        }
        if ($quantity > $this->available()) {
            throw new InsufficientStock($this->available(), $quantity, "only {$this->available()} available");
        }
        $wasLow = $this->isLow();
        $this->reserved += $quantity;
        $this->announce(0, 'reserved');
        $this->checkLow($wasLow);
    }

    /** Give held units back (order cancelled, payment expired, or the sale consumed them). */
    public function release(int $quantity): void
    {
        $this->reserved = max(0, $this->reserved - $quantity);
        $this->announce(0, 'released');
    }

    /** A StockChanged without a movement: the current level is announced again for consumers rebuilding their projections. */
    public function republish(string $reason = 'snapshot'): void
    {
        $this->announce(0, $reason);
    }

    /** The item had no cost yet and an import declares one (without any quantity). */
    public function declareCost(Money $cost): void
    {
        if ($this->avgCost === null) {
            $this->avgCost = $cost;
            $this->announce(0, 'opening');
        }
    }

    /** What catalog says about the variant changed (name, minimum level, category): no stock movement, no new version. */
    public function refresh(string $label, int $minLevel, ?string $categoryId): void
    {
        if ($minLevel < 0) {
            throw new InventoryError('minimum level cannot be negative', 'INVALID_MIN_LEVEL', 'min_level');
        }
        $wasLow = $this->isLow();
        [$this->label, $this->minLevel, $this->categoryId] = [$label, $minLevel, $categoryId];
        $this->checkLow($wasLow);
    }

    /** @return array<string, mixed> */
    public function toArray(bool $showCost): array
    {
        return [
            'id' => $this->id,
            'variant_id' => $this->variantId,
            'location_id' => $this->locationId,
            'category_id' => $this->categoryId,
            'label' => $this->label,
            'on_hand' => $this->onHand,
            'reserved' => $this->reserved,
            'available' => $this->available(),
            'min_level' => $this->minLevel,
            'low' => $this->isLow(),
            'avg_cost' => $showCost ? $this->avgCost?->toArray() : null,
            'value' => $showCost ? $this->value()?->toArray() : null,
            'version' => $this->version,
        ];
    }

    private function announce(int $delta, string $reason, ?string $reference = null): void
    {
        ++$this->version;
        $this->record(new StockChanged($this->id, $this->shopId, $this->version, $this->variantId, $this->locationId, $delta, $reason, $this->onHand, $this->reserved, $this->avgCost, $reference));
    }

    private function checkLow(bool $wasLow): void
    {
        if ($this->isLow() && !$wasLow) {
            $this->record(new LowStockDetected($this->id, $this->shopId, $this->variantId, $this->locationId, $this->label, $this->available(), $this->minLevel));
        }
    }
}
