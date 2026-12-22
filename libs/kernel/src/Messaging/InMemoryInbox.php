<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

final class InMemoryInbox implements Inbox
{
    /** @var array<string, true> */
    private array $seen = [];

    public function firstTime(string $messageId, string $consumer, string $type): bool
    {
        $key = $consumer.'|'.$messageId;
        if (isset($this->seen[$key])) {
            return false;
        }
        $this->seen[$key] = true;

        return true;
    }
}
