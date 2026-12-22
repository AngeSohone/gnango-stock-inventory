<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\ExpenseRepository;
use Gnango\Sales\Domain\Expense;
use Gnango\Sales\Domain\ExpenseCategory;

final readonly class DbalExpenseRepository implements ExpenseRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function add(Expense $e): void
    {
        $this->connection->insert('expenses', [
            'id' => $e->id, 'shop_id' => $e->shopId, 'spent_on' => $e->spentOn->format('Y-m-d'), 'category' => $e->category->value, 'label' => $e->label,
            'amount' => $e->amount->amount, 'currency' => $e->amount->currency->value, 'created_by' => $e->createdBy, 'created_at' => $e->createdAt->format('Y-m-d H:i:sP'),
        ]);
    }

    public function delete(string $shopId, string $id): bool
    {
        return $this->connection->executeStatement('DELETE FROM expenses WHERE shop_id = ? AND id = ?', [$shopId, $id]) > 0;
    }

    public function between(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, shop_id, spent_on, category, label, amount, currency, created_by, created_at FROM expenses WHERE shop_id = ? AND spent_on >= ? AND spent_on < ? ORDER BY spent_on, id LIMIT '.$limit,
            [$shopId, $from->format('Y-m-d'), $to->format('Y-m-d')],
        );

        return array_map(static fn (array $r): Expense => new Expense(
            (string) $r['id'], (string) $r['shop_id'], new \DateTimeImmutable((string) $r['spent_on'].' 00:00:00'), ExpenseCategory::from((string) $r['category']), (string) $r['label'],
            Money::of((int) $r['amount'], trim((string) $r['currency'])), $r['created_by'] === null ? null : (string) $r['created_by'], new \DateTimeImmutable((string) $r['created_at']),
        ), $rows);
    }
}
