<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\PaymentMethod;

/**
 * PostgreSQL. The `shop_id` conditions are a second line: row-level security (set by the unit of work) is
 * the first, so even a forgotten WHERE can never show another shop's rows.
 */
final readonly class DbalOrderRepository implements OrderRepository
{
    private const COLUMNS = 'id, shop_id, status, currency, payment_method, created_by, created_at, paid_at, version';

    public function __construct(private Connection $connection)
    {
    }

    public function add(Order $order): void
    {
        $total = $order->total();
        $this->connection->insert('orders', [
            'id' => $order->id,
            'shop_id' => $order->shopId,
            'status' => $order->status()->value,
            'currency' => $total->currency->value,
            'total_amount' => $total->amount,
            'created_by' => $order->createdBy,
            'created_at' => $order->createdAt->format('Y-m-d H:i:sP'),
            'version' => $order->version(),
        ]);
        foreach ($order->lines as $position => $line) {
            $this->connection->insert('order_lines', [
                'order_id' => $order->id,
                'position' => $position,
                'shop_id' => $order->shopId,
                'variant_id' => $line->variantId,
                'sku' => $line->sku,
                'label' => $line->label,
                'quantity' => $line->quantity,
                'unit_amount' => $line->unitPrice->amount,
            ]);
        }
    }

    public function update(Order $order): void
    {
        $this->connection->executeStatement(
            'UPDATE orders SET status = ?, payment_method = ?, paid_at = ?, version = ? WHERE shop_id = ? AND id = ?',
            [$order->status()->value, $order->method()?->value, $order->paidAt()?->format('Y-m-d H:i:sP'), $order->version(), $order->shopId, $order->id],
        );
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Order
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM orders WHERE shop_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $id]);

        return $row === false ? null : $this->order($row, $this->lines([(string) $row['id']])[(string) $row['id']] ?? []);
    }

    public function list(string $shopId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM orders WHERE shop_id = ? ORDER BY id DESC LIMIT '.$limit, [$shopId]);
        $lines = $this->lines(array_map(static fn (array $r): string => (string) $r['id'], $rows));

        return array_map(fn (array $r): Order => $this->order($r, $lines[(string) $r['id']] ?? []), $rows);
    }

    /**
     * @param list<string> $orderIds
     *
     * @return array<string, list<OrderLine>>
     */
    private function lines(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.order_id, l.variant_id, l.sku, l.label, l.quantity, l.unit_amount, o.currency
             FROM order_lines l JOIN orders o ON o.id = l.order_id
             WHERE l.order_id IN ('.implode(',', array_fill(0, count($orderIds), '?')).') ORDER BY l.order_id, l.position',
            $orderIds,
        );
        $byOrder = [];
        foreach ($rows as $r) {
            $byOrder[(string) $r['order_id']][] = new OrderLine((string) $r['variant_id'], (string) $r['sku'], (string) $r['label'], (int) $r['quantity'], Money::of((int) $r['unit_amount'], (string) $r['currency']));
        }

        return $byOrder;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<OrderLine>      $lines
     */
    private function order(array $row, array $lines): Order
    {
        return Order::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            $lines,
            OrderStatus::from((string) $row['status']),
            $row['payment_method'] === null ? null : PaymentMethod::from((string) $row['payment_method']),
            $row['created_by'] === null ? null : (string) $row['created_by'],
            new \DateTimeImmutable((string) $row['created_at']),
            $row['paid_at'] === null ? null : new \DateTimeImmutable((string) $row['paid_at']),
            (int) $row['version'],
        );
    }
}
