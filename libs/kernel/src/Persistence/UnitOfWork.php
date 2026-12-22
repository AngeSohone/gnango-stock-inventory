<?php

declare(strict_types=1);

namespace Gnango\Kernel\Persistence;

/**
 * One database transaction scoped to one shop. Everything done inside `$work` (repositories, events written
 * to the outbox) commits together or not at all; with PostgreSQL, row-level security shows only that shop's rows.
 */
interface UnitOfWork
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function transactional(?string $shopId, callable $work): mixed;

    /**
     * The same transaction for platform-level work that crosses shops (an administrator opening a shop, listing
     * every shop): row-level security is bypassed for this transaction only. Never reachable with a shop's identity.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function system(callable $work): mixed;
}
