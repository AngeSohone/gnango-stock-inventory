<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

/** Messages a consumer already handled: events are delivered at least once, handled exactly once. */
interface Inbox
{
    /** Records the message and tells whether it is new. Call it inside the handler's transaction. */
    public function firstTime(string $messageId, string $consumer, string $type): bool;
}
