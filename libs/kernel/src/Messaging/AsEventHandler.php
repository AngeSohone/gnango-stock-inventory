<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

/**
 * Marks an invokable class as the handler of one event type (`__invoke(array $envelope): void`).
 * Repeat the attribute to handle several types. The service container finds them by themselves.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class AsEventHandler
{
    public function __construct(public string $type)
    {
    }
}
