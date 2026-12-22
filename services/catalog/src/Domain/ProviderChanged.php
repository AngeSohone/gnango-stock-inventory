<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;

/** A provider was created (`catalog.provider.created.v1`) or changed (`catalog.provider.updated.v1`). */
final readonly class ProviderChanged implements DomainEvent, Versioned
{
    public function __construct(public string $providerId, public string $shopId, public int $version, public string $name, public int $leadTimeDays, public bool $active, public bool $created)
    {
    }

    public function type(): string
    {
        return $this->created ? 'catalog.provider.created.v1' : 'catalog.provider.updated.v1';
    }

    public function subject(): string
    {
        return $this->providerId;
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
        return ['provider_id' => $this->providerId, 'shop_id' => $this->shopId, 'name' => $this->name, 'lead_time_days' => $this->leadTimeDays, 'active' => $this->active];
    }
}
