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
    private const COLUMNS = 'id, shop_id, spent_on, category, label, amount, currency, created_by';

    public function __construct(private Connection $connection)
    {
    }

    public function add(Expense $e): void
    {
        $this->connection->insert('expenses', [
            'id' => $e->id, 'shop_id' => $e->shopId, 'spent_on' => $e->spentOn->format('Y-m-d'), 'category' => $e->category->value, 'label' => $e->label,
            'amount' => $e->amount->amount, 'currency' => $e->amount->currency->value, 'created_by' => $e->createdBy, 'created_at' => Rows::stamp(new \DateTimeImmutable()),
        ]);
    }

    public function delete(string $shopId, string $id): bool
    {
        return $this->connection->executeStatement('DELETE FROM expenses WHERE shop_id = ? AND id = ?', [$shopId, $id]) > 0;
    }

    public function get(string $shopId, string $id): ?Expense
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM expenses WHERE shop_id = ? AND id = ?', [$shopId, $id]);

        return $row === false ? null : $this->expense($row);
    }

    public function between(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM expenses WHERE shop_id = ? AND spent_on >= ? AND spent_on < ? ORDER BY spent_on DESC, id DESC LIMIT '.$limit,
            [$shopId, $from->format('Y-m-d'), $to->format('Y-m-d')],
        );

        return array_map($this->expense(...), $rows);
    }

    /** @param array<string, mixed> $r */
    private function expense(array $r): Expense
    {
        return new Expense(
            (string) $r['id'], (string) $r['shop_id'], new \DateTimeImmutable((string) $r['spent_on'].' 00:00:00'), ExpenseCategory::from((string) $r['category']), (string) $r['label'],
            Money::of((int) $r['amount'], trim((string) $r['currency'])), $r['created_by'] === null ? null : (string) $r['created_by'],
        );
    }
}
