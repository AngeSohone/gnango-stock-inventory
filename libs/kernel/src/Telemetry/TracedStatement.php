<?php

declare(strict_types=1);

namespace Gnango\Kernel\Telemetry;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/** @internal see DbalTracing */
final class TracedStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly string $sql, private readonly string $database)
    {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        return TracedConnection::traced($this->sql, $this->database, fn (): Result => parent::execute());
    }
}
