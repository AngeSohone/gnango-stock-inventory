<?php

declare(strict_types=1);

namespace Gnango\Kernel\Persistence;

/** Tests and the in-memory mode: there is nothing to commit or roll back. */
final class InMemoryUnitOfWork implements UnitOfWork
{
    public function transactional(?string $shopId, callable $work): mixed
    {
        return $work();
    }

    public function system(callable $work): mixed
    {
        return $work();
    }
}
