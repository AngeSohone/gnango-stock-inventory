<?php

declare(strict_types=1);

namespace Gnango\Kernel\Persistence;

use Doctrine\DBAL\Connection;

final class DbalUnitOfWork implements UnitOfWork
{
    private bool $inside = false;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function transactional(?string $shopId, callable $work): mixed
    {
        return $this->run($work, static function (Connection $c) use ($shopId): void {
            // `true` = local to this transaction: the scope vanishes at commit, a pooled connection never leaks it
            $c->executeQuery("SELECT set_config('app.shop_id', ?, true)", [$shopId ?? '']);
        });
    }

    public function system(callable $work): mixed
    {
        return $this->run($work, static function (Connection $c): void {
            $c->executeQuery("SELECT set_config('app.bypass_rls', 'on', true)");
        });
    }

    /**
     * @template T
     *
     * @param callable(): T              $work
     * @param callable(Connection): void $scope
     *
     * @return T
     */
    private function run(callable $work, callable $scope): mixed
    {
        if ($this->inside) {
            throw new \LogicException('transactions are not nested: one use case, one unit of work');
        }
        $this->inside = true;
        $this->connection->beginTransaction();
        try {
            $scope($this->connection);
            $result = $work();
            $this->connection->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $e;
        } finally {
            $this->inside = false;
        }
    }
}
