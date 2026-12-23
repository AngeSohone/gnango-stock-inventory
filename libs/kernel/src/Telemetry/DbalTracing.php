<?php

declare(strict_types=1);

namespace Gnango\Kernel\Telemetry;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * DBAL middleware: one CLIENT span per SQL statement and transaction step, inside the request's or the message's
 * trace (none outside a trace, so a worker's polling does not make a trace a second). The SQL text is recorded,
 * never the bound values (no personal data leaves).
 */
final readonly class DbalTracing implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[\SensitiveParameter] array $params): DriverConnection
            {
                $database = (string) ($params['dbname'] ?? '');

                return new TracedConnection(parent::connect($params), $database);
            }
        };
    }
}
