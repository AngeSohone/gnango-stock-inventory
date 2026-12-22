<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

use Doctrine\DBAL\Connection;

/** Stores an event and one delivery per subscribed consumer in one transaction, then wakes the consumers. */
final class BrokerPublisher implements EventPublisher
{
    private bool $ready = false;

    public function __construct(private readonly Connection $events)
    {
    }

    public function publish(array $envelope): void
    {
        if (!$this->ready) {
            BrokerSchema::ensure($this->events);
            $this->ready = true;
        }
        $type = (string) ($envelope['type'] ?? '');
        $id = (string) ($envelope['id'] ?? '');
        if ($type === '' || $id === '') {
            throw new \InvalidArgumentException('not a CloudEvent: id and type are required');
        }
        $this->events->transactional(function (Connection $c) use ($envelope, $type, $id): void {
            // ON CONFLICT: publishing the same event twice (a relay that crashed after publishing) changes nothing
            $c->executeStatement(
                'WITH ev AS (
                    INSERT INTO broker_events (id, type, envelope) VALUES (?, ?, CAST(? AS jsonb))
                    ON CONFLICT (id) DO NOTHING RETURNING seq)
                INSERT INTO broker_deliveries (consumer, seq)
                SELECT s.consumer, ev.seq FROM ev JOIN broker_subscriptions s ON s.type = ?',
                [$id, $type, json_encode($envelope, JSON_THROW_ON_ERROR), $type],
            );
            $c->executeQuery('SELECT pg_notify(?, ?)', [BrokerSchema::CHANNEL, $type]);
        });
    }
}
