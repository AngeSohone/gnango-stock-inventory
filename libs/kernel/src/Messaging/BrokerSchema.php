<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

use Doctrine\DBAL\Connection;

/**
 * The tables of the PostgreSQL broker, identical to the Python services' (`gnango_messaging.postgres`): PHP and
 * Python services can share one `events` database. Created on first start, idempotently.
 */
final class BrokerSchema
{
    public const CHANNEL = 'gnango_events';
    private const LOCK = 727_274;

    public static function ensure(Connection $events): void
    {
        $events->transactional(static function (Connection $c): void {
            $c->executeQuery('SELECT pg_advisory_xact_lock(?)', [self::LOCK]); // two services starting together do not race
            $c->executeStatement('CREATE TABLE IF NOT EXISTS broker_events (
                seq bigserial PRIMARY KEY, id text NOT NULL UNIQUE, type text NOT NULL,
                envelope jsonb NOT NULL, created_at timestamptz NOT NULL DEFAULT now())');
            $c->executeStatement('CREATE TABLE IF NOT EXISTS broker_subscriptions (
                consumer text NOT NULL, type text NOT NULL, PRIMARY KEY (consumer, type))');
            $c->executeStatement("CREATE TABLE IF NOT EXISTS broker_deliveries (
                consumer text NOT NULL, seq bigint NOT NULL REFERENCES broker_events (seq) ON DELETE CASCADE,
                state text NOT NULL DEFAULT 'pending', attempts int NOT NULL DEFAULT 0,
                next_attempt_at timestamptz NOT NULL DEFAULT now(), last_error text, done_at timestamptz,
                PRIMARY KEY (consumer, seq))");
            $c->executeStatement("CREATE INDEX IF NOT EXISTS ix_broker_deliveries_due
                ON broker_deliveries (consumer, next_attempt_at) WHERE state = 'pending'");
        });
    }
}
