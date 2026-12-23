<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;
use Gnango\Kernel\Money\Money;

/** What sales announces: a type, the thing it is about, its data and the version of that thing (consumers ignore a late one). */
final readonly class SalesEvent implements DomainEvent, Versioned
{
    public const ORDER_PLACED = 'sales.order.placed.v1';
    public const ORDER_PAID = 'sales.order.paid.v1';
    public const ORDER_SHIPPED = 'sales.order.shipped.v1';
    public const ORDER_CANCELLED = 'sales.order.cancelled.v1';
    public const ORDER_HOLD_EXTENDED = 'sales.order.hold-extended.v1';
    public const PAYMENT_CONFIRMED = 'sales.payment.confirmed.v1';
    public const SALE_COMPLETED = 'sales.sale.completed.v1';
    public const CUSTOMER_CHANGED = 'sales.customer.changed.v1';

    /** @param array<string, mixed> $data */
    public function __construct(private string $type, private string $subject, private string $shopId, private array $data, private int $version = 1)
    {
    }

    public function type(): string
    {
        return $this->type;
    }

    public function subject(): string
    {
        return $this->subject;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return $this->data;
    }

    /** @return array{amount: int, currency: string} */
    public static function money(Money $money): array
    {
        return $money->toArray();
    }
}
