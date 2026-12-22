<?php

declare(strict_types=1);

namespace Gnango\Kernel\Event;

abstract class AggregateRoot
{
    /** @var list<DomainEvent> */
    private array $pending = [];

    protected function record(DomainEvent $event): void
    {
        $this->pending[] = $event;
    }

    /** @return list<DomainEvent> */
    public function pullEvents(): array
    {
        $events = $this->pending;
        $this->pending = [];

        return $events;
    }
}
