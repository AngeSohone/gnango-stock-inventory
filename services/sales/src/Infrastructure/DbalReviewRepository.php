<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Sales\Application\ReviewRepository;
use Gnango\Sales\Domain\Review;

final readonly class DbalReviewRepository implements ReviewRepository
{
    private const COLUMNS = 'id, shop_id, product_id, order_id, author, rating, comment, hidden, created_at';

    public function __construct(private Connection $connection)
    {
    }

    public function add(Review $r): void
    {
        try {
            $this->connection->insert('reviews', [
                'id' => $r->id, 'shop_id' => $r->shopId, 'product_id' => $r->productId, 'order_id' => $r->orderId, 'author' => $r->author,
                'rating' => $r->rating, 'comment' => $r->comment, 'hidden' => $r->hidden ? 'true' : 'false', 'created_at' => $r->createdAt->format('Y-m-d H:i:sP'),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new AlreadyExists('this order already has a review for this subject');
        }
    }

    public function update(Review $r): void
    {
        $this->connection->executeStatement(
            'UPDATE reviews SET rating = ?, comment = ?, hidden = ?::boolean WHERE shop_id = ? AND id = ?',
            [$r->rating, $r->comment, $r->hidden ? 'true' : 'false', $r->shopId, $r->id],
        );
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Review
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM reviews WHERE shop_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $id]);

        return $row === false ? null : $this->review($row);
    }

    public function find(string $orderId, string $productId, bool $lock = false): ?Review
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM reviews WHERE order_id = ? AND product_id = ?'.($lock ? ' FOR UPDATE' : ''), [$orderId, $productId]);

        return $row === false ? null : $this->review($row);
    }

    public function list(string $shopId, ?string $productId, bool $visibleOnly, int $limit): array
    {
        $where = 'shop_id = ?';
        $params = [$shopId];
        if ($productId !== null) {
            $where .= ' AND product_id = ?';
            $params[] = $productId;
        }
        if ($visibleOnly) {
            $where .= ' AND NOT hidden';
        }
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM reviews WHERE '.$where.' ORDER BY id DESC LIMIT '.$limit, $params);

        return array_map($this->review(...), $rows);
    }

    public function summary(string $shopId, string $productId): array
    {
        $row = $this->connection->fetchAssociative('SELECT count(*) AS n, round(avg(rating), 1) AS average FROM reviews WHERE shop_id = ? AND product_id = ? AND NOT hidden', [$shopId, $productId]);
        $count = (int) ($row['n'] ?? 0);

        return ['count' => $count, 'average' => $count === 0 || $row === false ? null : (float) $row['average']];
    }

    public function forOrder(string $shopId, string $orderId): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM reviews WHERE shop_id = ? AND order_id = ? ORDER BY id', [$shopId, $orderId]);

        return array_map($this->review(...), $rows);
    }

    public function summaries(string $shopId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT product_id, count(*) AS n, round(avg(rating), 1) AS average FROM reviews WHERE shop_id = ? AND NOT hidden AND product_id IN ('.implode(',', array_fill(0, count($productIds), '?')).') GROUP BY product_id',
            [$shopId, ...$productIds],
        );
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row['product_id']] = ['count' => (int) $row['n'], 'average' => (float) $row['average']];
        }

        return $found;
    }

    /** @param array<string, mixed> $row */
    private function review(array $row): Review
    {
        return new Review(
            (string) $row['id'], (string) $row['shop_id'], (string) $row['product_id'], (string) $row['order_id'], (string) $row['author'],
            (int) $row['rating'], $row['comment'] === null ? null : (string) $row['comment'], new \DateTimeImmutable((string) $row['created_at']), (bool) $row['hidden'],
        );
    }
}
