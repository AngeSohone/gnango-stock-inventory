<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

interface EventPublisher
{
    /**
     * Publishes one CloudEvent. Must throw when the event was not stored: the outbox keeps it and retries.
     *
     * @param array<string, mixed> $envelope
     */
    public function publish(array $envelope): void;
}
