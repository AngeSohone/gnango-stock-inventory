<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Event\DomainEvent;

/** A plain announcement (reservation held or refused, transfer done): a type, the thing it is about and its data. */
final readonly class InventoryEvent implements DomainEvent
{
    public const RESERVATION_HELD = 'inventory.reservation.held.v1';
    public const RESERVATION_REFUSED = 'inventory.reservation.refused.v1';
    public const TRANSFER_DONE = 'inventory.transfer.done.v1';

    /** @param array<string, mixed> $data */
    public function __construct(private string $type, private string $subject, private string $shopId, private array $data)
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

    public function data(): array
    {
        return $this->data;
    }
}
