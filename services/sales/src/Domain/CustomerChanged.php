<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class CustomerChanged implements DomainEvent
{
    /** @param array<string, string> $socials */
    public function __construct(public string $customerId, public string $shopId, public string $phone, public string $name, public array $socials)
    {
    }

    public function type(): string
    {
        return 'sales.customer.changed.v1';
    }

    public function subject(): string
    {
        return $this->customerId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function data(): array
    {
        return ['customer_id' => $this->customerId, 'phone' => $this->phone, 'name' => $this->name, 'socials' => (object) $this->socials];
    }
}
