<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\SaleRepository;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\DeliveryOption;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\Sale;

final readonly class DbalSaleRepository implements SaleRepository
{
    private const COLUMNS = 'id, shop_id, order_id, order_number, receipt_number, token, channel, customer_id, buyer, lines, total_amount, currency, payment_method, paid_at, campaign_id,
        sold_by, delivery_fee_amount, delivery_option, delivery_tax_bp, version';

    public function __construct(private Connection $connection)
    {
    }

    public function add(Sale $s): void
    {
        $this->connection->insert('sales', [
            'id' => $s->id, 'shop_id' => $s->shopId, 'order_id' => $s->orderId, 'order_number' => $s->orderNumber, 'receipt_number' => $s->receiptNumber, 'token' => $s->token,
            'channel' => $s->channel->value, 'customer_id' => $s->buyer->customerId,
            'buyer' => Rows::json(['customer_id' => $s->buyer->customerId, 'name' => $s->buyer->name, 'phone' => $s->buyer->phone, 'social_handle' => $s->buyer->socialHandle, 'email' => $s->buyer->email]),
            'lines' => Rows::json(array_map(static fn (OrderLine $l): array => $l->toArray(), $s->lines)),
            'total_amount' => $s->total->amount, 'currency' => $s->total->currency->value, 'payment_method' => $s->paymentMethod->value, 'paid_at' => Rows::stamp($s->paidAt),
            'campaign_id' => $s->campaignId, 'sold_by' => $s->soldBy, 'delivery_fee_amount' => $s->deliveryFee->amount ?? 0, 'delivery_option' => $s->deliveryOption->value,
            'delivery_tax_bp' => $s->deliveryTaxBp, 'version' => $s->version,
        ]);
    }

    public function get(string $shopId, string $id): ?Sale
    {
        return $this->one('shop_id = ? AND id = ?', [$shopId, $id]);
    }

    public function forOrder(string $shopId, string $orderId): ?Sale
    {
        return $this->one('shop_id = ? AND order_id = ?', [$shopId, $orderId]);
    }

    public function byToken(string $token): ?Sale
    {
        return $token === '' ? null : $this->one('token = ?', [$token]);
    }

    public function search(string $shopId, ?Channel $channel, ?string $customerId, ?string $after, int $limit): array
    {
        $where = 'shop_id = ?';
        $params = [$shopId];
        foreach ([['channel', $channel?->value], ['customer_id', $customerId]] as [$column, $value]) {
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

    public function between(string $shopId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        return $this->many('shop_id = ? AND paid_at >= ? AND paid_at < ?', [$shopId, Rows::stamp($start), Rows::stamp($end)], 'paid_at, id', 100000);
    }

    /** @param list<mixed> $params */
    private function one(string $where, array $params): ?Sale
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM sales WHERE '.$where, $params);

        return $row === false ? null : $this->sale($row);
    }

    /**
     * @param list<mixed> $params
     *
     * @return list<Sale>
     */
    private function many(string $where, array $params, string $order, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM sales WHERE '.$where.' ORDER BY '.$order.' LIMIT '.$limit, $params);

        return array_map($this->sale(...), $rows);
    }

    /** @param array<string, mixed> $row */
    private function sale(array $row): Sale
    {
        $currency = Currency::from(trim((string) $row['currency']));
        /** @var array<string, mixed> $buyer */
        $buyer = json_decode((string) $row['buyer'], true, 8, \JSON_THROW_ON_ERROR);

        return new Sale(
            (string) $row['id'], (string) $row['shop_id'], (string) $row['order_id'], (string) $row['order_number'], (string) $row['receipt_number'], Channel::from((string) $row['channel']),
            new Buyer((string) ($buyer['customer_id'] ?? $row['customer_id']), (string) ($buyer['name'] ?? ''), (string) ($buyer['phone'] ?? ''), Rows::string($buyer['social_handle'] ?? null), Rows::string($buyer['email'] ?? null)),
            array_map(OrderLine::fromArray(...), Rows::lines($row['lines'])), new Money((int) $row['total_amount'], $currency), PaymentMethod::from((string) $row['payment_method']),
            Rows::time($row['paid_at']), Rows::string($row['campaign_id']), Rows::string($row['sold_by']), (string) $row['token'],
            (int) $row['delivery_fee_amount'] === 0 ? null : new Money((int) $row['delivery_fee_amount'], $currency), DeliveryOption::from((string) $row['delivery_option']), (int) $row['delivery_tax_bp'],
            (int) $row['version'],
        );
    }
}
