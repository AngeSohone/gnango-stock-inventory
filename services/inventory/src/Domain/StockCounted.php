<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;

final readonly class StockCounted implements DomainEvent, Versioned
{
    /** @param list<array{variant_id: string, delta: ?int}> $differences */
    public function __construct(public string $countId, public string $shopId, public int $version, public string $locationId, public int $lines, public array $differences)
    {
    }

    public function type(): string
    {
        return 'inventory.count.validated.v1';
    }

    public function subject(): string
    {
        return $this->countId;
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
        return ['location_id' => $this->locationId, 'lines' => $this->lines, 'differences' => $this->differences];
    }
}
