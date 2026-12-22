<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

/** The stock of one variant in one location. */
final class StockItem extends AggregateRoot
{
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $variantId,
        public readonly string $locationId,
        public readonly string $label,
        private int $onHand,
        private readonly int $reserved,
        public readonly int $minLevel,
        private int $version,
    ) {
    }

    public static function open(string $shopId, string $variantId, string $locationId, string $label, int $minLevel = 0): self
    {
        return new self(Ids::new(), $shopId, $variantId, $locationId, $label, 0, 0, max(0, $minLevel), 1);
    }

    /** Rebuilds a stored item: no validation and no event. */
    public static function restore(string $id, string $shopId, string $variantId, string $locationId, string $label, int $onHand, int $reserved, int $minLevel, int $version): self
    {
        return new self($id, $shopId, $variantId, $locationId, $label, $onHand, $reserved, $minLevel, $version);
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

    public function version(): int
    {
        return $this->version;
    }

    /** At or below the minimum level (only when a minimum is set). */
    public function isLow(): bool
    {
        return $this->minLevel > 0 && $this->available() <= $this->minLevel;
    }

    /**
     * Changes the level and returns the journal line. The stock never goes below zero, except for a sale
     * (`$allowNegative`): the goods have left, so the count was wrong, and the book must say so.
     */
    public function apply(int $quantity, MovementReason $reason, \DateTimeImmutable $now, ?string $reference = null, ?string $note = null, ?string $actorId = null, bool $allowNegative = false): StockMovement
    {
        if ($quantity === 0) {
            throw new InvalidValue('a stock movement cannot be zero', 'quantity');
        }
        if ($reason === MovementReason::LOSS && $quantity > 0) {
            throw new InvalidValue('a loss must decrease stock', 'quantity');
        }
        if ($reason === MovementReason::RETURN && $quantity < 0) {
            throw new InvalidValue('a return must increase stock', 'quantity');
        }
        if ($reason === MovementReason::SALE && $quantity > 0) {
            throw new InvalidValue('a sale must decrease stock', 'quantity');
        }
        if (($reason === MovementReason::SUPPLY || $reason === MovementReason::OPENING) && $quantity < 0) {
            throw new InvalidValue("a {$reason->value} must increase stock", 'quantity');
        }
        $after = $this->onHand + $quantity;
        if ($after < 0 && !$allowNegative) {
            throw new InsufficientStock($this->onHand, -$quantity);
        }
        $this->onHand = $after;
        ++$this->version;
        $this->record(new StockChanged($this->id, $this->shopId, $this->variantId, $this->locationId, $quantity, $reason->value, $after, $this->reserved));

        return new StockMovement(Ids::new(), $this->shopId, $this->variantId, $this->locationId, $quantity, $reason, $after, $now, $reference, $note, $actorId);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'variant_id' => $this->variantId,
            'location_id' => $this->locationId,
            'label' => $this->label,
            'on_hand' => $this->onHand,
            'reserved' => $this->reserved,
            'available' => $this->available(),
            'low' => $this->isLow(),
            'version' => $this->version,
        ];
    }
}
