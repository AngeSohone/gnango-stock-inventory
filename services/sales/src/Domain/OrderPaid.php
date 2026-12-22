<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\DomainEvent;

/** The sale is confirmed: stock can be taken out, and the figures counted. */
final readonly class OrderPaid implements DomainEvent
{
    /** @param list<array<string, mixed>> $lines */
    public function __construct(
        public string $orderId,
        public string $shopId,
        public string $number,
        public string $channel,
        public int $total,
        public string $currency,
        public string $method,
        public string $receiptNumber,
        public array $lines,
    ) {
    }

    public function type(): string
    {
        return 'sales.order.paid.v1';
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
            'channel' => $this->channel,
            'total' => ['amount' => $this->total, 'currency' => $this->currency],
            'payment_method' => $this->method,
            'receipt_number' => $this->receiptNumber,
            'lines' => $this->lines,
        ];
    }
}
