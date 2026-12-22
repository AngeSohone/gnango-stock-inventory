<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\DomainEvent;

/** The sale is undone: the goods come back to the stock. */
final readonly class OrderRefunded implements DomainEvent
{
    /** @param list<array<string, mixed>> $lines */
    public function __construct(public string $orderId, public string $shopId, public string $number, public int $total, public string $currency, public string $reason, public array $lines)
    {
    }

    public function type(): string
    {
        return 'sales.order.refunded.v1';
    }

    public function subject(): string
    {
        return $this->orderId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function data(): array
    {
        return [
            'order_id' => $this->orderId,
            'number' => $this->number,
            'total' => ['amount' => $this->total, 'currency' => $this->currency],
            'reason' => $this->reason,
            'lines' => $this->lines,
        ];
    }
}
