<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

/**
 * A physical count of one location (all of it, or one category). Lines start with the expected quantity; counters enter what
 * they find; validation posts the differences as `count` movements.
 */
final class StockCount extends AggregateRoot
{
    /** @param list<CountLine> $lines */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $locationId,
        private array $lines,
        public readonly \DateTimeImmutable $createdAt,
        public readonly string $createdBy,
        public readonly string $name,
        public readonly ?string $categoryId,
        private CountStatus $status,
        private ?\DateTimeImmutable $validatedAt,
        private ?string $validatedBy,
        private int $version,
    ) {
    }

    /** @param list<CountSnapshot> $snapshot */
    public static function start(string $shopId, string $locationId, array $snapshot, \DateTimeImmutable $now, string $by, string $name = '', ?string $categoryId = null): self
    {
        $lines = array_map(static fn (CountSnapshot $s): CountLine => new CountLine($s->variantId, $s->label, max($s->onHand, 0), $s->unitCost), $snapshot);
        usort($lines, static fn (CountLine $a, CountLine $b): int => mb_strtolower($a->label) <=> mb_strtolower($b->label));

        return new self(Ids::new(), $shopId, $locationId, $lines, $now, $by, mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 80), $categoryId, CountStatus::OPEN, null, null, 1);
    }

    /** @param list<CountLine> $lines */
    public static function restore(string $id, string $shopId, string $locationId, array $lines, \DateTimeImmutable $createdAt, string $createdBy, string $name, ?string $categoryId, CountStatus $status, ?\DateTimeImmutable $validatedAt, ?string $validatedBy, int $version): self
    {
        return new self($id, $shopId, $locationId, $lines, $createdAt, $createdBy, $name, $categoryId, $status, $validatedAt, $validatedBy, $version);
    }

    /** @return list<CountLine> */
    public function lines(): array
    {
        return $this->lines;
    }

    public function status(): CountStatus
    {
        return $this->status;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function validatedAt(): ?\DateTimeImmutable
    {
        return $this->validatedAt;
    }

    public function validatedBy(): ?string
    {
        return $this->validatedBy;
    }

    public function line(string $variantId): ?CountLine
    {
        foreach ($this->lines as $line) {
            if ($line->variantId === $variantId) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Record counted quantities (null clears a line). A product not expected here but found on the shelf joins the count with
     * `$found` (its expected quantity is what the system has, often 0).
     *
     * @param array<string, ?int>          $counted
     * @param array<string, CountSnapshot> $found
     */
    public function enter(array $counted, array $found = []): void
    {
        $this->mustBeOpen();
        foreach ($counted as $variantId => $quantity) {
            if ($quantity !== null && ($quantity < 0 || $quantity > 1_000_000)) {
                throw new InventoryError('a counted quantity is 0 to 1,000,000', 'INVALID_COUNTED_QUANTITY', 'lines');
            }
            $line = $this->line((string) $variantId);
            if ($line === null) {
                $snapshot = $found[$variantId] ?? throw new NotFound('this product is not in the count');
                if (count($this->lines) >= 10_000) {
                    throw new InventoryError('a count holds at most 10,000 lines', 'COUNT_TOO_LARGE');
                }
                $line = new CountLine((string) $variantId, $snapshot->label, max($snapshot->onHand, 0), $snapshot->unitCost);
                $this->lines[] = $line;
            }
            $line->counted = $quantity;
        }
        ++$this->version;
    }

    /** @return list<CountLine> */
    public function differences(): array
    {
        return array_values(array_filter($this->lines, static fn (CountLine $l): bool => (bool) $l->difference()));
    }

    /**
     * Lines not counted are left as they are; the others get their difference posted.
     *
     * @return list<CountLine> the lines whose difference must be posted
     */
    public function validate(\DateTimeImmutable $now, string $by): array
    {
        $this->mustBeOpen();
        $counted = array_filter($this->lines, static fn (CountLine $l): bool => $l->counted !== null);
        if ($counted === []) {
            throw new InventoryError('count at least one product before validating', 'NOTHING_COUNTED');
        }
        [$this->status, $this->validatedAt, $this->validatedBy] = [CountStatus::VALIDATED, $now, $by];
        ++$this->version;
        $differences = $this->differences();
        $this->record(new StockCounted($this->id, $this->shopId, $this->version, $this->locationId, count($counted), array_map(static fn (CountLine $l): array => ['variant_id' => $l->variantId, 'delta' => $l->difference()], $differences)));

        return $differences;
    }

    public function cancel(): void
    {
        $this->mustBeOpen();
        $this->status = CountStatus::CANCELLED;
        ++$this->version;
    }

    private function mustBeOpen(): void
    {
        if ($this->status !== CountStatus::OPEN) {
            throw new InventoryError("the count is {$this->status->value}", 'INVALID_COUNT_STATE');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(bool $withLines, bool $showCost): array
    {
        $counted = array_filter($this->lines, static fn (CountLine $l): bool => $l->counted !== null);
        $differences = $this->differences();
        $currency = null;
        $value = 0;
        $lines = [];
        foreach ($this->lines as $line) {
            $cost = $line->unitCost;
            $difference = $line->difference();
            $worth = null;
            if ($cost !== null && $difference !== null) {
                $worth = ['amount' => $cost->amount * $difference, 'currency' => $cost->currency->value];
                $currency = $cost->currency->value;
                $value += $worth['amount'];
            }
            $lines[] = [
                'variant_id' => $line->variantId,
                'label' => $line->label,
                'expected' => $line->expected,
                'counted' => $line->counted,
                'difference' => $line->difference(),
                'difference_value' => $showCost ? $worth : null,
            ];
        }

        return [
            'id' => $this->id,
            'location_id' => $this->locationId,
            'name' => $this->name,
            'category_id' => $this->categoryId,
            'status' => $this->status->value,
            'lines' => $withLines ? $lines : [],
            'counted_lines' => count($counted),
            'total_lines' => count($this->lines),
            'differences' => count($differences),
            'difference_value' => $showCost && $currency !== null ? ['amount' => $value, 'currency' => $currency] : null,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'created_by' => $this->createdBy,
            'validated_at' => $this->validatedAt?->format(\DATE_ATOM),
            'version' => $this->version,
        ];
    }
}
