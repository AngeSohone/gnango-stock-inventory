<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

/** A sale: lines at the price of the moment, paid once or cancelled before payment. */
final class Order extends AggregateRoot
{
    public const MAX_LINES = 100;
    public const MAX_QUANTITY = 9999;

    /** @param list<OrderLine> $lines */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly array $lines,
        private OrderStatus $status,
        private ?PaymentMethod $method,
        public readonly ?string $createdBy,
        public readonly \DateTimeImmutable $createdAt,
        private ?\DateTimeImmutable $paidAt,
        private int $version,
    ) {
    }

    /** @param list<OrderLine> $lines */
    public static function place(string $shopId, array $lines, \DateTimeImmutable $now, ?string $createdBy): self
    {
        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw new InvalidValue('an order has 1 to '.self::MAX_LINES.' lines', 'lines');
        }
        $variants = array_map(static fn (OrderLine $l): string => $l->variantId, $lines);
        if (count($variants) !== count(array_unique($variants))) {
            throw new InvalidValue('a variant appears twice: add up its quantity', 'lines');
        }
        foreach ($lines as $line) {
            if ($line->quantity < 1 || $line->quantity > self::MAX_QUANTITY) {
                throw new InvalidValue('a quantity is between 1 and '.self::MAX_QUANTITY, 'quantity');
            }
            if ($line->unitPrice->currency !== $lines[0]->unitPrice->currency) {
                throw new InvalidValue('all the lines of an order use one currency', 'lines');
            }
        }

        return new self(Ids::new(), $shopId, $lines, OrderStatus::PENDING, null, $createdBy, $now, null, 1);
    }

    /**
     * Rebuilds a stored order: no validation and no event.
     *
     * @param list<OrderLine> $lines
     */
    public static function restore(string $id, string $shopId, array $lines, OrderStatus $status, ?PaymentMethod $method, ?string $createdBy, \DateTimeImmutable $createdAt, ?\DateTimeImmutable $paidAt, int $version): self
    {
        return new self($id, $shopId, $lines, $status, $method, $createdBy, $createdAt, $paidAt, $version);
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function method(): ?PaymentMethod
    {
        return $this->method;
    }

    public function paidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function total(): Money
    {
        $total = $this->lines[0]->total();
        foreach (array_slice($this->lines, 1) as $line) {
            $total = $total->plus($line->total());
        }

        return $total;
    }

    public function pay(PaymentMethod $method, \DateTimeImmutable $now): void
    {
        $this->mustBePending('paid');
        $this->status = OrderStatus::PAID;
        $this->method = $method;
        $this->paidAt = $now;
        ++$this->version;
        $total = $this->total();
        $this->record(new OrderPaid(
            $this->id,
            $this->shopId,
            $total->amount,
            $total->currency->value,
            $method->value,
            array_map(static fn (OrderLine $l): array => ['variant_id' => $l->variantId, 'sku' => $l->sku, 'quantity' => $l->quantity], $this->lines),
        ));
    }

    public function cancel(): void
    {
        $this->mustBePending('cancelled');
        $this->status = OrderStatus::CANCELLED;
        ++$this->version;
        $this->record(new OrderCancelled($this->id, $this->shopId));
    }

    private function mustBePending(string $to): void
    {
        if ($this->status !== OrderStatus::PENDING) {
            throw new InvalidOrderState("a {$this->status->value} order cannot be {$to}");
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'lines' => array_map(static fn (OrderLine $l): array => $l->toArray(), $this->lines),
            'total' => $this->total()->toArray(),
            'payment_method' => $this->method?->value,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'paid_at' => $this->paidAt?->format(\DATE_ATOM),
            'version' => $this->version,
        ];
    }
}
