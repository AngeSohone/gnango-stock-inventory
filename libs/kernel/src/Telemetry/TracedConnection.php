<?php

declare(strict_types=1);

namespace Gnango\Kernel\Telemetry;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;

/** @internal see DbalTracing */
final class TracedConnection extends AbstractConnectionMiddleware
{
    public function __construct(Connection $connection, private readonly string $database)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new TracedStatement(parent::prepare($sql), $sql, $this->database);
    }

    public function query(string $sql): Result
    {
        return self::traced($sql, $this->database, fn (): Result => parent::query($sql));
    }

    public function exec(string $sql): int|string
    {
        return self::traced($sql, $this->database, fn (): int|string => parent::exec($sql));
    }

    public function beginTransaction(): void
    {
        self::traced('BEGIN', $this->database, fn () => parent::beginTransaction());
    }

    public function commit(): void
    {
        self::traced('COMMIT', $this->database, fn () => parent::commit());
    }

    public function rollBack(): void
    {
        self::traced('ROLLBACK', $this->database, fn () => parent::rollBack());
    }

    /**
     * @template T
     *
     * @param callable(): T $run
     *
     * @return T
     */
    public static function traced(string $sql, string $database, callable $run): mixed
    {
        if (!Span::getCurrent()->getContext()->isValid()) {
            return $run();
        }
        $operation = strtoupper((string) strtok(ltrim($sql), " \n\t("));
        $name = trim($operation.' '.$database);
        $span = Telemetry::tracer('gnango.db')->spanBuilder($name !== '' ? $name : 'SQL')
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('db.system.name', 'postgresql')
            ->setAttribute('db.namespace', $database)
            ->setAttribute('db.operation.name', $operation)
            ->setAttribute('db.query.text', mb_substr($sql, 0, 2000))
            ->startSpan();
        try {
            return $run();
        } catch (\Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());

            throw $e;
        } finally {
            $span->end();
        }
    }
}
