<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\ExpenseRepository;
use Gnango\Sales\Domain\Expense;

final class InMemoryExpenseRepository implements ExpenseRepository
{
    /** @var array<string, Expense> */
    private array $expenses = [];

    public function add(Expense $expense): void
    {
        $this->expenses[$expense->id] = $expense;
    }

    public function delete(string $shopId, string $id): bool
    {
        if (($this->expenses[$id] ?? null)?->shopId !== $shopId) {
            return false;
        }
        unset($this->expenses[$id]);

        return true;
    }

    public function get(string $shopId, string $id): ?Expense
    {
        $e = $this->expenses[$id] ?? null;

        return $e !== null && $e->shopId === $shopId ? $e : null;
    }

    public function between(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit): array
    {
        $mine = array_values(array_filter($this->expenses, static fn (Expense $e): bool => $e->shopId === $shopId && $e->spentOn >= $from && $e->spentOn < $to));
        usort($mine, static fn (Expense $a, Expense $b): int => [$b->spentOn, $b->id] <=> [$a->spentOn, $a->id]);

        return array_slice($mine, 0, $limit);
    }
}
