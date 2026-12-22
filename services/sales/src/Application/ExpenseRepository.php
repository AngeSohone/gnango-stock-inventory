<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Expense;

interface ExpenseRepository
{
    public function add(Expense $expense): void;

    /** Whether it existed. */
    public function delete(string $shopId, string $id): bool;

    /** @return list<Expense> from `$from` (included) to `$to` (excluded), oldest first */
    public function between(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit): array;
}
