<?php

declare(strict_types=1);

namespace Gnango\Kernel\Event;

/** Stand-in for the transactional outbox + broker (Doctrine outbox and Messenger come next). */
final class InMemoryEventBus implements EventBus
{
    /** @var list<DomainEvent> */
    private array $published = [];

    public function publish(array $events): void
    {
        array_push($this->published, ...$events);
    }

    /** @return list<DomainEvent> */
    public function published(): array
    {
        return $this->published;
    }
}
