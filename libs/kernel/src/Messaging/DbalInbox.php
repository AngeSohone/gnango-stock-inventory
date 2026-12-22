<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

use Doctrine\DBAL\Connection;

final readonly class DbalInbox implements Inbox
{
    public function __construct(private Connection $connection)
    {
    }

    public function firstTime(string $messageId, string $consumer, string $type): bool
    {
        // The primary key decides, even when two workers get the same message at once: the second INSERT waits for
        // the first transaction, then finds the row and inserts nothing. If the handler later fails, the row is
        // rolled back with it, so the redelivery is handled.
        return 1 === $this->connection->executeStatement(
            'INSERT INTO inbox (message_id, consumer, message_type) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
            [$messageId, $consumer, $type],
        );
    }
}
