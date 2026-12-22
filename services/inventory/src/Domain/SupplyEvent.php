<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;

final readonly class SupplyEvent implements DomainEvent, Versioned
{
    public const RECEIVED = 'inventory.supply.received.v1';
    public const RETURNED = 'inventory.supply.returned.v1';

    /** @param array<string, mixed> $data */
    public function __construct(private string $type, public string $supplyId, public string $shopId, public int $version, private array $data)
    {
    }

    public function type(): string
    {
        return $this->type;
    }

    public function subject(): string
    {
        return $this->supplyId;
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
}
