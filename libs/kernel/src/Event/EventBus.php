<?php

declare(strict_types=1);

namespace Gnango\Kernel\Event;

interface EventBus
{
    /** @param list<DomainEvent> $events */
    public function publish(array $events): void;
}
