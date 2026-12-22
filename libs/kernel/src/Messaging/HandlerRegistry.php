<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

use Gnango\Kernel\Persistence\UnitOfWork;

/**
 * The service's event handlers by type, each wrapped so that one delivery is ONE transaction scoped to the
 * event's shop: inbox check, handler, inbox record commit together or not at all.
 */
final readonly class HandlerRegistry
{
    /** @param iterable<string, callable(array<string, mixed>): void> $handlers indexed by event type */
    public function __construct(
        private iterable $handlers,
        private UnitOfWork $unitOfWork,
        private Inbox $inbox,
        private string $consumer,
    ) {
    }

    /** @return array<string, callable(array<string, mixed>): void> */
    public function callables(): array
    {
        $wrapped = [];
        foreach ($this->handlers as $type => $handler) {
            $wrapped[(string) $type] = fn (array $envelope) => $this->unitOfWork->transactional(
                isset($envelope['shopid']) && is_string($envelope['shopid']) ? $envelope['shopid'] : null,
                function () use ($envelope, $handler, $type): void {
                    if (!$this->inbox->firstTime((string) ($envelope['id'] ?? ''), $this->consumer, $type)) {
                        return;
                    }
                    $handler($envelope);
                },
            );
        }

        return $wrapped;
    }
}
