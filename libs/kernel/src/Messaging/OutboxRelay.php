<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

use Doctrine\DBAL\Connection;

/**
 * Publishes the unpublished outbox rows in creation order. Several relays can run at once: rows are claimed with
 * FOR UPDATE SKIP LOCKED. A row is marked published only after the broker stored the event (at least once; the
 * broker ignores a second copy of the same event id).
 */
final readonly class OutboxRelay
{
    public function __construct(private Connection $service, private EventPublisher $publisher, private int $batch = 100)
    {
    }

    /** @return int events published by this call */
    public function runOnce(): int
    {
        return $this->service->transactional(function (Connection $c): int {
            $rows = $c->fetchAllAssociative(
                'SELECT id, routing_key, envelope FROM outbox WHERE published_at IS NULL
                 ORDER BY created_at, id LIMIT ? FOR UPDATE SKIP LOCKED',
                [$this->batch],
            );
            $published = 0;
            foreach ($rows as $row) {
                try {
                    $envelope = json_decode((string) $row['envelope'], true, 32, JSON_THROW_ON_ERROR);
                    $this->publisher->publish(is_array($envelope) ? $envelope : []);
                } catch (\Throwable $e) {
                    // broker down or event refused: keep the order, try again on the next run
                    $c->executeStatement(
                        'UPDATE outbox SET attempts = attempts + 1, last_error = ? WHERE id = ?',
                        [mb_substr($e->getMessage(), 0, 500), $row['id']],
                    );
                    break;
                }
                $c->executeStatement('UPDATE outbox SET published_at = now() WHERE id = ?', [$row['id']]);
                ++$published;
            }

            return $published;
        });
    }
}
