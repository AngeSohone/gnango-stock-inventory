<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\VersionConflict;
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

/**
 * PostgreSQL. The `shop_id` conditions are a second line: row-level security (set by the unit of work) is the first, so even a
 * forgotten WHERE can never show another shop's rows.
 */
final readonly class DbalOrderRepository implements OrderRepository
{
    private const COLUMNS = 'id, shop_id, number, token, channel, status, customer_id, buyer_name, buyer_phone, buyer_email, buyer_handle, lines, currency, created_at, expires_at, campaign_id,
        created_by, note, paid_at, closed_reason, shortages, delivery, delivery_fee, delivery_option, delivery_tax_bp, pay_on_delivery, courier_token, courier_phone, courier_fee,
        courier_settled_at, language, carrier, tracking_code, tracking_url, shipped_at, delivered_at, review_invited_at, version';

    public function __construct(private Connection $connection)
    {
    }

    public function add(Order $o): void
    {
        try {
            $this->connection->insert('orders', [
                'id' => $o->id, 'shop_id' => $o->shopId, 'number' => $o->number, 'token' => $o->token, 'channel' => $o->channel->value, 'customer_id' => $o->buyer->customerId,
                'currency' => $o->currency->value, 'created_at' => Rows::stamp($o->createdAt), 'campaign_id' => $o->campaignId, 'created_by' => $o->createdBy,
                'buyer_name' => $o->buyer->name, 'buyer_phone' => $o->buyer->phone, 'buyer_email' => $o->buyer->email, 'buyer_handle' => $o->buyer->socialHandle,
                'lines' => Rows::json(array_map(static fn (OrderLine $l): array => $l->toArray(), $o->lines)), 'version' => $o->version,
            ] + $this->values($o));
        } catch (UniqueConstraintViolationException) {
            throw new AlreadyExists('this order number was just taken, retry');
        }
    }

    public function save(Order $o): void
    {
        $values = $this->values($o);
        $changed = $this->connection->executeStatement(
            'UPDATE orders SET '.implode(', ', array_map(static fn (string $k): string => $k.' = ?', array_keys($values))).', version = version + 1 WHERE shop_id = ? AND id = ? AND version = ?',
            [...array_values($values), $o->shopId, $o->id, $o->version],
        );
        if ($changed !== 1) {
            throw new VersionConflict('the order was modified by someone else');
        }
        ++$o->version;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Order
    {
        return $this->one('shop_id = ? AND id = ?', [$shopId, $id], $lock);
    }

    public function byToken(string $token): ?Order
    {
        return $token === '' ? null : $this->one('token = ?', [$token], false);
    }

    public function byCourierToken(string $token): ?Order
    {
        return $token === '' ? null : $this->one('courier_token = ?', [$token], false);
    }

    public function search(string $shopId, ?OrderStatus $status, ?Channel $channel, ?string $customerId, ?string $after, int $limit): array
    {
        $where = 'shop_id = ?';
        $params = [$shopId];
        foreach ([['status', $status?->value], ['channel', $channel?->value], ['customer_id', $customerId]] as [$column, $value]) {
            if ($value !== null) {
                $where .= " AND {$column} = ?";
                $params[] = $value;
            }
        }
        if ($after !== null) {
            $where .= ' AND id < ?';
            $params[] = $after;
        }

        return $this->many($where, $params, 'id DESC', $limit);
    }

    public function overdue(\DateTimeImmutable $now, int $limit): array
    {
        return $this->many("status IN ('placed', 'awaiting_payment') AND expires_at <= ?", [Rows::stamp($now)], 'expires_at', $limit);
    }

    public function createdBetween(string $shopId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        return $this->many('shop_id = ? AND created_at >= ? AND created_at < ?', [$shopId, Rows::stamp($start), Rows::stamp($end)], 'created_at, id', 100000);
    }

    public function dueForReview(\DateTimeImmutable $before, int $limit): array
    {
        return $this->many("status = 'paid' AND review_invited_at IS NULL AND COALESCE(delivered_at, shipped_at, paid_at) <= ?", [Rows::stamp($before)], 'COALESCE(delivered_at, shipped_at, paid_at)', $limit);
    }

    /** @return array<string, mixed> */
    private function values(Order $o): array
    {
        return [
            'status' => $o->status->value,
            'buyer_name' => $o->buyer->name,
            'buyer_phone' => $o->buyer->phone,
            'buyer_email' => $o->buyer->email,
            'buyer_handle' => $o->buyer->socialHandle,
            'total_amount' => $o->total()->amount,
            'expires_at' => Rows::stamp($o->expiresAt),
            'note' => $o->note,
            'paid_at' => Rows::stamp($o->paidAt),
            'closed_reason' => $o->closedReason,
            'shortages' => Rows::json($o->shortages),
            'delivery' => $o->delivery === null ? null : Rows::json($o->delivery->toArray()),
            'delivery_fee' => $o->deliveryFee?->amount,
            'delivery_option' => $o->deliveryOption->value,
            'delivery_tax_bp' => $o->deliveryTaxBp,
            'pay_on_delivery' => $o->payOnDelivery ? 'true' : 'false',
            'courier_token' => $o->courierToken,
            'courier_phone' => $o->courierPhone,
            'courier_fee' => $o->courierFee,
            'courier_settled_at' => Rows::stamp($o->courierSettledAt),
            'language' => $o->language,
            'carrier' => $o->carrier,
            'tracking_code' => $o->trackingCode,
            'tracking_url' => $o->trackingUrl,
            'shipped_at' => Rows::stamp($o->shippedAt),
            'delivered_at' => Rows::stamp($o->deliveredAt),
            'review_invited_at' => Rows::stamp($o->reviewInvitedAt),
        ];
    }

    /** @param list<mixed> $params */
    private function one(string $where, array $params, bool $lock): ?Order
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM orders WHERE '.$where.($lock ? ' FOR UPDATE' : ''), $params);

        return $row === false ? null : $this->order($row);
    }

    /**
     * @param list<mixed> $params
     *
     * @return list<Order>
     */
    private function many(string $where, array $params, string $order, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM orders WHERE '.$where.' ORDER BY '.$order.' LIMIT '.$limit, $params);

        return array_map($this->order(...), $rows);
    }

    /** @param array<string, mixed> $row */
    private function order(array $row): Order
    {
        $currency = Currency::from(trim((string) $row['currency']));
        $delivery = $row['delivery'] === null ? null : json_decode((string) $row['delivery'], true, 8, \JSON_THROW_ON_ERROR);

        return new Order(
            (string) $row['id'],
            (string) $row['shop_id'],
            (string) $row['number'],
            Channel::from((string) $row['channel']),
            new Buyer((string) $row['customer_id'], (string) $row['buyer_name'], (string) $row['buyer_phone'], Rows::string($row['buyer_handle']), Rows::string($row['buyer_email'])),
            array_map(OrderLine::fromArray(...), Rows::lines($row['lines'])),
            $currency,
            Rows::time($row['created_at']),
            OrderStatus::from((string) $row['status']),
            (string) $row['token'],
            Rows::optionalTime($row['expires_at']),
            Rows::string($row['campaign_id']),
            Rows::string($row['created_by']),
            Rows::string($row['note']),
            Rows::optionalTime($row['paid_at']),
            Rows::string($row['closed_reason']),
            Rows::lines($row['shortages']),
            is_array($delivery) ? new DeliveryAddress((string) $delivery['line'], (string) $delivery['city'], $delivery['country'] ?? null, $delivery['landmark'] ?? null) : null,
            $row['delivery_fee'] === null || (int) $row['delivery_fee'] === 0 ? null : new Money((int) $row['delivery_fee'], $currency),
            DeliveryOption::from((string) $row['delivery_option']),
            (int) $row['delivery_tax_bp'],
            Rows::bool($row['pay_on_delivery']),
            Rows::string($row['courier_token']),
            Rows::string($row['courier_phone']),
            $row['courier_fee'] === null ? null : (int) $row['courier_fee'],
            Rows::optionalTime($row['courier_settled_at']),
            (string) $row['language'],
            Rows::string($row['carrier']),
            Rows::string($row['tracking_code']),
            Rows::string($row['tracking_url']),
            Rows::optionalTime($row['shipped_at']),
            Rows::optionalTime($row['delivered_at']),
            Rows::optionalTime($row['review_invited_at']),
            (int) $row['version'],
        );
    }
}
