<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** An order to a provider: lines, fees and discount. Receiving it raises the stock at the landed cost. */
final class Supply extends AggregateRoot
{
    /** @param list<SupplyLine> $lines */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly Currency $currency,
        private array $lines,
        private int $fees,
        private int $discount,
        private ?string $providerId,
        private ?string $reference,
        private ?string $notes,
        private SupplyStatus $status,
        private ?string $locationId,
        private ?\DateTimeImmutable $receivedAt,
        private int $version,
    ) {
    }

    /** @param list<SupplyLineSpec> $lines */
    public static function create(string $shopId, Currency $currency, array $lines, ?string $providerId = null, ?Money $fees = null, ?Money $discount = null, ?string $reference = null, ?string $notes = null): self
    {
        $supply = new self(Ids::new(), $shopId, $currency, [], 0, 0, $providerId, null, null, SupplyStatus::DRAFT, null, null, 1);
        $supply->edit($lines, $fees, $discount, $providerId, $reference, $notes);

        return $supply;
    }

    /**
     * @param list<SupplyLine> $lines
     */
    public static function restore(string $id, string $shopId, Currency $currency, array $lines, int $fees, int $discount, ?string $providerId, ?string $reference, ?string $notes, SupplyStatus $status, ?string $locationId, ?\DateTimeImmutable $receivedAt, int $version): self
    {
        return new self($id, $shopId, $currency, $lines, $fees, $discount, $providerId, $reference, $notes, $status, $locationId, $receivedAt, $version);
    }

    // -- queries ---------------------------------------------------------------------------------------

    /** @return list<SupplyLine> */
    public function lines(): array
    {
        return $this->lines;
    }

    public function status(): SupplyStatus
    {
        return $this->status;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function providerId(): ?string
    {
        return $this->providerId;
    }

    public function locationId(): ?string
    {
        return $this->locationId;
    }

    public function receivedAt(): ?\DateTimeImmutable
    {
        return $this->receivedAt;
    }

    public function reference(): ?string
    {
        return $this->reference;
    }

    public function notes(): ?string
    {
        return $this->notes;
    }

    public function fees(): int
    {
        return $this->fees;
    }

    public function discount(): int
    {
        return $this->discount;
    }

    public function subtotal(): int
    {
        return array_sum(array_map(static fn (SupplyLine $l): int => $l->value(), $this->lines));
    }

    public function total(): int
    {
        return $this->subtotal() + $this->fees - $this->discount;
    }

    public function line(string $lineId): SupplyLine
    {
        foreach ($this->lines as $line) {
            if ($line->id === $lineId) {
                return $line;
            }
        }

        throw new NotFound('supply line not found');
    }

    // -- commands --------------------------------------------------------------------------------------

    /**
     * @param ?list<SupplyLineSpec> $lines
     */
    public function update(?array $lines = null, ?Money $fees = null, ?Money $discount = null, ?string $providerId = null, ?string $reference = null, ?string $notes = null): void
    {
        $this->edit($lines, $fees, $discount, $providerId, $reference, $notes);
        ++$this->version;
    }

    public function markOrdered(): void
    {
        if ($this->status !== SupplyStatus::DRAFT) {
            throw new InventoryError("only a draft can be ordered (status: {$this->status->value})", 'INVALID_SUPPLY_STATE');
        }
        $this->status = SupplyStatus::ORDERED;
        ++$this->version;
    }

    public function cancel(): void
    {
        $this->mustBeEditable('cancelled');
        $this->status = SupplyStatus::CANCELLED;
        ++$this->version;
    }

    /**
     * Receive all remaining quantities, or the given ones per line. Fees and discount are spread over the lines pro rata to their
     * ordered value, giving each line a landed unit cost.
     *
     * @param ?array<string, int> $quantities line id => quantity
     *
     * @return list<Reception>
     */
    public function receive(string $locationId, \DateTimeImmutable $now, ?array $quantities = null): array
    {
        if (!in_array($this->status, [SupplyStatus::DRAFT, SupplyStatus::ORDERED, SupplyStatus::PARTIALLY_RECEIVED], true)) {
            throw new InventoryError("a {$this->status->value} supply cannot be received", 'INVALID_SUPPLY_STATE');
        }
        if ($this->locationId !== null && $this->locationId !== $locationId) {
            throw new InventoryError('all receptions of a supply go to the same location', 'LOCATION_MISMATCH');
        }
        $wanted = $quantities ?? [];
        if ($quantities === null) {
            foreach ($this->lines as $line) {
                if ($line->remaining() > 0) {
                    $wanted[$line->id] = $line->remaining();
                }
            }
        }
        if ($wanted === [] || array_sum($wanted) === 0) {
            throw new InventoryError('nothing to receive', 'NOTHING_TO_RECEIVE');
        }
        $extras = Cost::allocate($this->fees - $this->discount, array_map(static fn (SupplyLine $l): int => $l->value(), $this->lines));
        $landed = [];
        foreach ($this->lines as $i => $line) {
            $landed[$line->id] = max(0, $line->unitCost->amount + Cost::divide($extras[$i], $line->quantityOrdered));
        }
        $receptions = [];
        foreach ($wanted as $lineId => $quantity) {
            $line = $this->line($lineId);
            if ($quantity < 0 || $quantity > $line->remaining()) {
                throw new InventoryError("can receive between 0 and {$line->remaining()} of '{$line->label}'", 'INVALID_RECEIVED_QUANTITY');
            }
            if ($quantity > 0) {
                $line->quantityReceived += $quantity;
                $receptions[] = new Reception($line, $quantity, new Money($landed[$line->id], $this->currency));
            }
        }
        $complete = array_filter($this->lines, static fn (SupplyLine $l): bool => $l->remaining() > 0) === [];
        $this->status = $complete ? SupplyStatus::RECEIVED : SupplyStatus::PARTIALLY_RECEIVED;
        [$this->locationId, $this->receivedAt] = [$locationId, $now];
        ++$this->version;
        $this->record(new SupplyEvent(SupplyEvent::RECEIVED, $this->id, $this->shopId, $this->version, [
            'provider_id' => $this->providerId,
            'reference' => $this->reference,
            'location_id' => $locationId,
            'complete' => $complete,
            'lines' => array_map(static fn (Reception $r): array => ['variant_id' => $r->line->variantId, 'label' => $r->line->label, 'quantity' => $r->quantity, 'landed_unit_cost' => $r->landedUnitCost->toArray()], $receptions),
        ]));

        return $receptions;
    }

    /**
     * Send received goods back to the provider; the stock leaves the supply's location.
     *
     * @param array<string, int> $quantities line id => quantity
     *
     * @return list<array{SupplyLine, int}>
     */
    public function returnToProvider(array $quantities, ?string $reason = null): array
    {
        if (!in_array($this->status, [SupplyStatus::PARTIALLY_RECEIVED, SupplyStatus::RECEIVED], true)) {
            throw new InventoryError('only received goods can be returned', 'INVALID_SUPPLY_STATE');
        }
        $returned = [];
        foreach ($quantities as $lineId => $quantity) {
            $line = $this->line($lineId);
            if ($quantity < 0 || $quantity > $line->returnable()) {
                throw new InventoryError("can return between 0 and {$line->returnable()} of '{$line->label}'", 'INVALID_RETURNED_QUANTITY');
            }
            if ($quantity > 0) {
                $line->quantityReturned += $quantity;
                $returned[] = [$line, $quantity];
            }
        }
        if ($returned === []) {
            throw new InventoryError('nothing to return', 'NOTHING_TO_RETURN');
        }
        ++$this->version;
        $clean = mb_substr(trim((string) $reason), 0, 300);
        $this->record(new SupplyEvent(SupplyEvent::RETURNED, $this->id, $this->shopId, $this->version, [
            'provider_id' => $this->providerId,
            'reason' => $clean === '' ? null : $clean,
            'lines' => array_map(static fn (array $r): array => ['variant_id' => $r[0]->variantId, 'label' => $r[0]->label, 'quantity' => $r[1]], $returned),
        ]));

        return $returned;
    }

    // -- internals -------------------------------------------------------------------------------------

    /** @param ?list<SupplyLineSpec> $lines */
    private function edit(?array $lines, ?Money $fees, ?Money $discount, ?string $providerId, ?string $reference, ?string $notes): void
    {
        $this->mustBeEditable('edited');
        if ($lines !== null) {
            $this->lines = $this->buildLines($lines);
        }
        foreach (['fees' => $fees, 'discount' => $discount] as $name => $amount) {
            if ($amount !== null) {
                if ($amount->currency !== $this->currency) {
                    throw new InventoryError("supply is in {$this->currency->value}, got {$amount->currency->value}", 'CURRENCY_MISMATCH', $name);
                }
                $this->{$name} = $amount->amount;
            }
        }
        if ($this->total() < 0) {
            throw new InventoryError('discount is larger than the supply value', 'DISCOUNT_TOO_LARGE', 'discount');
        }
        if ($providerId !== null) {
            $this->providerId = $providerId;
        }
        if ($reference !== null) {
            $clean = mb_substr(trim($reference), 0, 80);
            $this->reference = $clean === '' ? null : $clean;
        }
        if ($notes !== null) {
            $clean = mb_substr(trim($notes), 0, 1000);
            $this->notes = $clean === '' ? null : $clean;
        }
    }

    private function mustBeEditable(string $verb): void
    {
        if ($this->status !== SupplyStatus::DRAFT && $this->status !== SupplyStatus::ORDERED) {
            throw new InventoryError("a {$this->status->value} supply can no longer be {$verb}", 'INVALID_SUPPLY_STATE');
        }
    }

    /**
     * @param list<SupplyLineSpec> $specs
     *
     * @return list<SupplyLine>
     */
    private function buildLines(array $specs): array
    {
        if ($specs === []) {
            throw new InventoryError('a supply needs at least one line', 'LINES_REQUIRED', 'lines');
        }
        if (count(array_unique(array_map(static fn (SupplyLineSpec $s): string => $s->variantId, $specs))) !== count($specs)) {
            throw new InventoryError('each product variant may appear only once', 'DUPLICATE_LINE', 'lines');
        }
        $lines = [];
        foreach ($specs as $spec) {
            if ($spec->unitCost->currency !== $this->currency) {
                throw new InventoryError("supply is in {$this->currency->value}, got {$spec->unitCost->currency->value}", 'CURRENCY_MISMATCH', 'lines');
            }
            if ($spec->quantity <= 0) {
                throw new InventoryError('quantities must be positive', 'INVALID_QUANTITY', 'lines');
            }
            $label = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $spec->label)), 0, 160);
            $lines[] = new SupplyLine(Ids::new(), $spec->variantId, $label === '' ? 'variant '.substr($spec->variantId, 0, 8) : $label, $spec->quantity, $spec->unitCost);
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $money = fn (int $amount): array => (new Money(max($amount, 0), $this->currency))->toArray();

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'currency' => $this->currency->value,
            'provider_id' => $this->providerId,
            'reference' => $this->reference,
            'notes' => $this->notes,
            'lines' => array_map(fn (SupplyLine $l): array => [
                'id' => $l->id,
                'variant_id' => $l->variantId,
                'label' => $l->label,
                'quantity_ordered' => $l->quantityOrdered,
                'quantity_received' => $l->quantityReceived,
                'quantity_returned' => $l->quantityReturned,
                'remaining' => $l->remaining(),
                'unit_cost' => $l->unitCost->toArray(),
            ], $this->lines),
            'subtotal' => $money($this->subtotal()),
            'fees' => $money($this->fees),
            'discount' => $money($this->discount),
            'total' => $money($this->total()),
            'location_id' => $this->locationId,
            'received_at' => $this->receivedAt?->format(\DATE_ATOM),
            'version' => $this->version,
        ];
    }
}
