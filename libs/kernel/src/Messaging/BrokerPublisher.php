<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Telemetry\Telemetry;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;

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
        // a PRODUCER span in the trace that produced the event (the request that wrote it to the outbox)
        $span = Telemetry::tracer('gnango.messaging')->spanBuilder($type.' publish')
            ->setSpanKind(SpanKind::KIND_PRODUCER)
            ->setParent(Telemetry::extract($envelope))
            ->setAttribute('messaging.system', 'postgresql')
            ->setAttribute('messaging.operation.type', 'send')
            ->setAttribute('messaging.destination.name', 'broker_events')
            ->setAttribute('messaging.message.id', $id)
            ->startSpan();
        $scope = $span->activate();
        try {
            $this->store($envelope, $type, $id);
        } catch (\Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());

            throw $e;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    /** @param array<string, mixed> $envelope */
    private function store(array $envelope, string $type, string $id): void
    {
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
