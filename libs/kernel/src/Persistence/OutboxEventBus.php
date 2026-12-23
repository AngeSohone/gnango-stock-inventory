<?php

declare(strict_types=1);

namespace Gnango\Kernel\Persistence;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Event\Versioned;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Telemetry\Telemetry;

/**
 * Transactional outbox: events are written as CloudEvents envelopes in the SAME transaction as the data that
 * produced them, so an event exists if and only if the change was committed. A relay (worker) publishes them
 * to the broker afterwards and sets `published_at`.
 */
final readonly class OutboxEventBus implements EventBus
{
    public function __construct(private Connection $connection, private Clock $clock, private string $source)
    {
    }

    public function publish(array $events): void
    {
        foreach ($events as $event) {
            $this->write($event);
        }
    }

    private function write(DomainEvent $event): void
    {
        $envelope = [
            'specversion' => '1.0',
            'id' => Ids::new(),
            'source' => $this->source,
            'type' => $event->type(),
            'subject' => $event->subject(),
            'shopid' => $event->shopId(),
            'time' => $this->clock->now()->format(\DATE_ATOM),
            'datacontenttype' => 'application/json',
            'data' => $event->data(),
        ];
        if ($event instanceof Versioned) {
            $envelope['aggregateversion'] = $event->aggregateVersion();
        }
        $envelope += Telemetry::carrier(); // traceparent / tracestate: the consumer's span joins this trace
        $this->connection->executeStatement(
            'INSERT INTO outbox (id, routing_key, envelope, created_at) VALUES (?, ?, ?, ?)',
            [$envelope['id'], $event->type(), json_encode($envelope, JSON_THROW_ON_ERROR), $this->clock->now()->format('Y-m-d H:i:sP')],
        );
    }
}
