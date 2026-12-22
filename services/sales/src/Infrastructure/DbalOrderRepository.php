<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\DeliveryOption;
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
    private const COLUMNS = 'id, shop_id, number, token, channel, buyer_name, buyer_phone, buyer_email, buyer_handle, currency, created_at, created_by, customer_id, note, delivery, delivery_fee,
        delivery_option, delivery_tax_bp, status, payment_method, receipt_number, paid_at, carrier, tracking_code, tracking_url, shipped_at, refunded_at, refund_reason, version';

    public function __construct(private Connection $connection)
    {
    }

    public function add(Order $order): void
    {
        $total = $order->total();
        try {
            $this->connection->insert('orders', [
                'id' => $order->id,
                'shop_id' => $order->shopId,
                'number' => $order->number,
                'token' => $order->token,
                'channel' => $order->channel->value,
                'status' => $order->status()->value,
                'currency' => $order->currency->value,
                'total_amount' => $total->amount,
                'buyer_name' => $order->buyer->name,
                'buyer_phone' => $order->buyer->phone,
                'buyer_email' => $order->buyer->email,
                'buyer_handle' => $order->buyer->handle,
                'delivery' => $order->delivery === null ? null : json_encode($order->delivery->toArray(), JSON_THROW_ON_ERROR),
                'delivery_fee' => $order->deliveryFee?->amount,
                'delivery_option' => $order->deliveryOption->value,
                'delivery_tax_bp' => $order->deliveryTaxBp,
                'note' => $order->note,
                'payment_method' => $order->method()?->value,
                'receipt_number' => $order->receiptNumber(),
                'created_by' => $order->createdBy,
                'customer_id' => $order->customerId,
                'created_at' => $order->createdAt->format('Y-m-d H:i:sP'),
                'paid_at' => $order->paidAt()?->format('Y-m-d H:i:sP'),
                'version' => $order->version(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new AlreadyExists('this order number was just taken, retry');
        }
        foreach ($order->lines as $position => $line) {
            $this->connection->insert('order_lines', [
                'order_id' => $order->id,
                'position' => $position,
                'shop_id' => $order->shopId,
                'variant_id' => $line->variantId,
                'product_id' => $line->productId,
                'sku' => $line->sku,
                'label' => $line->label,
                'quantity' => $line->quantity,
                'unit_amount' => $line->unitPrice->amount,
                'tax_bp' => $line->taxBp,
            ]);
        }
    }

    public function update(Order $order): void
    {
        $this->connection->executeStatement(
            'UPDATE orders SET status = ?, payment_method = ?, receipt_number = ?, paid_at = ?, carrier = ?, tracking_code = ?, tracking_url = ?,
                shipped_at = ?, refunded_at = ?, refund_reason = ?, version = ? WHERE shop_id = ? AND id = ?',
            [
                $order->status()->value,
                $order->method()?->value,
                $order->receiptNumber(),
                $order->paidAt()?->format('Y-m-d H:i:sP'),
                $order->carrier(),
                $order->trackingCode(),
                $order->trackingUrl(),
                $order->shippedAt()?->format('Y-m-d H:i:sP'),
                $order->refundedAt()?->format('Y-m-d H:i:sP'),
                $order->refundReason(),
                $order->version(),
                $order->shopId,
                $order->id,
            ],
        );
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Order
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM orders WHERE shop_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $id]);

        return $row === false ? null : $this->order($row, $this->lines([(string) $row['id']])[(string) $row['id']] ?? []);
    }

    public function byToken(string $token, bool $lock = false): ?Order
    {
        if ($token === '') {
            return null;
        }
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM orders WHERE token = ?'.($lock ? ' FOR UPDATE' : ''), [$token]);

        return $row === false ? null : $this->order($row, $this->lines([(string) $row['id']])[(string) $row['id']] ?? []);
    }

    public function paidBetween(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->many("shop_id = ? AND status IN ('paid', 'shipped') AND paid_at >= ? AND paid_at < ?", [$shopId, $from->format('Y-m-d H:i:sP'), $to->format('Y-m-d H:i:sP')], 'paid_at, id');
    }

    public function createdBetween(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->many('shop_id = ? AND created_at >= ? AND created_at < ?', [$shopId, $from->format('Y-m-d H:i:sP'), $to->format('Y-m-d H:i:sP')], 'created_at, id');
    }

    /**
     * @param list<string> $params
     *
     * @return list<Order>
     */
    private function many(string $where, array $params, string $order): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM orders WHERE '.$where.' ORDER BY '.$order, $params);
        $lines = $this->lines(array_map(static fn (array $r): string => (string) $r['id'], $rows));

        return array_map(fn (array $r): Order => $this->order($r, $lines[(string) $r['id']] ?? []), $rows);
    }

    public function list(string $shopId, ?OrderStatus $status, ?Channel $channel, ?string $customerId, int $limit): array
    {
        $where = 'shop_id = ?';
        $params = [$shopId];
        if ($status !== null) {
            $where .= ' AND status = ?';
            $params[] = $status->value;
        }
        if ($channel !== null) {
            $where .= ' AND channel = ?';
            $params[] = $channel->value;
        }
        if ($customerId !== null) {
            $where .= ' AND customer_id = ?';
            $params[] = $customerId;
        }
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM orders WHERE '.$where.' ORDER BY id DESC LIMIT '.$limit, $params);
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
            'SELECT l.order_id, l.variant_id, l.product_id, l.sku, l.label, l.quantity, l.unit_amount, l.tax_bp, o.currency
             FROM order_lines l JOIN orders o ON o.id = l.order_id
             WHERE l.order_id IN ('.implode(',', array_fill(0, count($orderIds), '?')).') ORDER BY l.order_id, l.position',
            $orderIds,
        );
        $byOrder = [];
        foreach ($rows as $r) {
            $byOrder[(string) $r['order_id']][] = new OrderLine((string) $r['variant_id'], (string) $r['sku'], (string) $r['label'], (int) $r['quantity'], Money::of((int) $r['unit_amount'], trim((string) $r['currency'])), (int) $r['tax_bp'], $r['product_id'] === null ? null : (string) $r['product_id']);
        }

        return $byOrder;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<OrderLine>      $lines
     */
    private function order(array $row, array $lines): Order
    {
        $currency = Currency::from(trim((string) $row['currency']));
        /** @var array{line: string, city: string, country: ?string, landmark: ?string}|null $delivery */
        $delivery = $row['delivery'] === null ? null : json_decode((string) $row['delivery'], true, 8, JSON_THROW_ON_ERROR);
        $date = static fn (mixed $v): ?\DateTimeImmutable => $v === null ? null : new \DateTimeImmutable((string) $v);
        $text = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

        return Order::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            (string) $row['number'],
            (string) $row['token'],
            Channel::from((string) $row['channel']),
            new Buyer((string) $row['buyer_name'], (string) $row['buyer_phone'], $text($row['buyer_email']), $text($row['buyer_handle'])),
            $lines,
            $currency,
            new \DateTimeImmutable((string) $row['created_at']),
            $text($row['created_by']),
            $text($row['customer_id']),
            $text($row['note']),
            $delivery === null ? null : new DeliveryAddress($delivery['line'], $delivery['city'], $delivery['country'], $delivery['landmark']),
            $row['delivery_fee'] === null ? null : new Money((int) $row['delivery_fee'], $currency),
            DeliveryOption::from((string) $row['delivery_option']),
            (int) $row['delivery_tax_bp'],
            OrderStatus::from((string) $row['status']),
            $row['payment_method'] === null ? null : PaymentMethod::from((string) $row['payment_method']),
            $text($row['receipt_number']),
            $date($row['paid_at']),
            $text($row['carrier']),
            $text($row['tracking_code']),
            $text($row['tracking_url']),
            $date($row['shipped_at']),
            $date($row['refunded_at']),
            $text($row['refund_reason']),
            (int) $row['version'],
        );
    }
}
