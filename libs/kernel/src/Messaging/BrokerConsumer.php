<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Gnango\Kernel\Telemetry\Telemetry;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;

/**
 * Handles the events a service subscribed to. A delivery is claimed with FOR UPDATE SKIP LOCKED and a lease, so
 * several workers share the load and one that dies gives the delivery back when its lease ends. A failed handler
 * is retried after `retryDelay` seconds; after `maxAttempts` the delivery is parked as `dead` (alert on them).
 * As with RabbitMQ, an event published before a consumer ever subscribed is not delivered to it.
 */
final class BrokerConsumer
{
    private bool $listening = false;
    private ?CounterInterface $processed = null;

    /**
     * @param array<string, callable(array<string, mixed>): void> $handlers by event type
     * @param (callable(string, bool): void)|null                 $log      a line, and whether it reports a failure
     */
    public function __construct(
        private readonly Connection $events,
        private readonly string $service,
        private readonly array $handlers,
        private readonly int $maxAttempts = 4,
        private readonly float $retryDelay = 10.0,
        private readonly float $lease = 60.0,
        private readonly int $batch = 20,
        private readonly mixed $log = null,
    ) {
    }

    public function start(): void
    {
        BrokerSchema::ensure($this->events);
        $types = array_keys($this->handlers);
        $this->events->transactional(function (Connection $c) use ($types): void {
            if ($types === []) {
                $c->executeStatement('DELETE FROM broker_subscriptions WHERE consumer = ?', [$this->service]);

                return;
            }
            $c->executeStatement(
                'DELETE FROM broker_subscriptions WHERE consumer = ? AND NOT (type = ANY(string_to_array(?, \',\')))',
                [$this->service, implode(',', $types)],
            );
            foreach ($types as $type) {
                $c->executeStatement('INSERT INTO broker_subscriptions (consumer, type) VALUES (?, ?) ON CONFLICT DO NOTHING', [$this->service, $type]);
            }
        });
    }

    /** @return int deliveries claimed and handled (or failed) by this call */
    public function runOnce(): int
    {
        $claimed = $this->claim();
        foreach ($claimed as [$seq, $attempts, $envelope]) {
            $this->handle($seq, $attempts, $envelope);
        }

        return count($claimed);
    }

    /** @return list<array{int, int, array<string, mixed>}> */
    private function claim(): array
    {
        return $this->events->transactional(function (Connection $c): array {
            $rows = $c->fetchAllAssociative(
                "WITH due AS (
                    SELECT seq FROM broker_deliveries
                    WHERE consumer = ? AND state = 'pending' AND next_attempt_at <= now()
                    ORDER BY seq LIMIT ? FOR UPDATE SKIP LOCKED)
                 UPDATE broker_deliveries d
                 SET attempts = d.attempts + 1, next_attempt_at = now() + make_interval(secs => CAST(? AS double precision))
                 FROM due WHERE d.consumer = ? AND d.seq = due.seq
                 RETURNING d.seq, d.attempts",
                [$this->service, $this->batch, $this->lease, $this->service],
            );
            if ($rows === []) {
                return [];
            }
            $attempts = [];
            foreach ($rows as $row) {
                $attempts[(int) $row['seq']] = (int) $row['attempts'];
            }
            $events = $c->fetchAllAssociative(
                'SELECT seq, envelope FROM broker_events WHERE seq IN (?) ORDER BY seq',
                [array_keys($attempts)],
                [ArrayParameterType::INTEGER],
            );
            $out = [];
            foreach ($events as $event) {
                $envelope = json_decode((string) $event['envelope'], true, 32, JSON_THROW_ON_ERROR);
                $out[] = [(int) $event['seq'], $attempts[(int) $event['seq']], is_array($envelope) ? $envelope : []];
            }

            return $out;
        });
    }

    /**
     * One CONSUMER span per delivery, in the producer's trace (`traceparent` of the envelope); the handler's SQL nests
     * under it. `gnango.messages.processed` counts the outcomes (done, retry, dead) per event type.
     *
     * @param array<string, mixed> $envelope
     */
    private function handle(int $seq, int $attempts, array $envelope): void
    {
        $type = (string) ($envelope['type'] ?? '');
        $span = Telemetry::tracer('gnango.messaging')->spanBuilder($type.' process')
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setParent(Telemetry::extract($envelope))
            ->setAttribute('messaging.system', 'postgresql')
            ->setAttribute('messaging.operation.type', 'process')
            ->setAttribute('messaging.destination.name', $this->service)
            ->setAttribute('messaging.message.id', (string) ($envelope['id'] ?? ''))
            ->setAttribute('messaging.message.delivery_attempt', $attempts)
            ->setAttribute('gnango.shop_id', is_string($envelope['shopid'] ?? null) ? $envelope['shopid'] : '')
            ->startSpan();
        $scope = $span->activate();
        $outcome = 'done';
        try {
            $handler = $this->handlers[$type] ?? null;
            if ($handler !== null) {
                $handler($envelope);
            }
            $this->events->executeStatement(
                "UPDATE broker_deliveries SET state = 'done', done_at = now(), last_error = NULL WHERE consumer = ? AND seq = ?",
                [$this->service, $seq],
            );
            $this->say("{$this->service} handled {$type}");
        } catch (\Throwable $e) {
            $parked = $attempts >= $this->maxAttempts;
            $outcome = $parked ? 'dead' : 'retry';
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());
            $this->events->executeStatement(
                'UPDATE broker_deliveries SET state = ?, last_error = ?,
                 next_attempt_at = now() + make_interval(secs => CAST(? AS double precision)) WHERE consumer = ? AND seq = ?',
                [$parked ? 'dead' : 'pending', mb_substr($e->getMessage(), 0, 500), $this->retryDelay, $this->service, $seq],
            );
            $this->say("{$this->service} failed on {$type} (attempt {$attempts}".($parked ? ', parked' : '').'): '.$e->getMessage(), true);
        } finally {
            $scope->detach();
            $span->end();
        }
        $this->processed ??= Telemetry::meter('gnango.messaging')->createCounter('gnango.messages.processed', '{message}', 'Event deliveries handled by the consumer, by outcome');
        $this->processed->add(1, ['messaging.destination.name' => $this->service, 'gnango.event_type' => $type, 'gnango.outcome' => $outcome]);
    }

    /** Handled deliveries and events older than `$olderThanSeconds` go; pending and dead ones stay. */
    public function purge(int $olderThanSeconds = 604800): void
    {
        $this->events->executeStatement(
            "DELETE FROM broker_events e WHERE e.created_at < now() - make_interval(secs => ?)
             AND NOT EXISTS (SELECT 1 FROM broker_deliveries d WHERE d.seq = e.seq AND d.state <> 'done')",
            [$olderThanSeconds],
        );
    }

    /** Sleeps until something is published (LISTEN/NOTIFY) or the timeout ends; polling covers a missed notification. */
    public function wait(int $milliseconds): void
    {
        $native = $this->events->getNativeConnection();
        if (!$native instanceof \PDO || !method_exists($native, 'pgsqlGetNotify')) { // @phpstan-ignore function.alreadyNarrowedType
            usleep($milliseconds * 1000);

            return;
        }
        if (!$this->listening) {
            $native->exec('LISTEN '.BrokerSchema::CHANNEL);
            $this->listening = true;
        }
        $native->pgsqlGetNotify(\PDO::FETCH_ASSOC, $milliseconds);
    }

    private function say(string $line, bool $error = false): void
    {
        if (is_callable($this->log)) {
            ($this->log)($line, $error);
        }
    }
}
