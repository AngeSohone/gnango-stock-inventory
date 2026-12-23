<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentStatus;

final readonly class DbalPaymentRepository implements PaymentRepository
{
    private const COLUMNS = 'id, shop_id, order_id, method, amount, currency, status, provider_ref, checkout_url, qr_payload, failure_reason, created_at, confirmed_at, version';

    public function __construct(private Connection $connection)
    {
    }

    public function add(Payment $p): void
    {
        $this->connection->insert('payments', [
            'id' => $p->id, 'shop_id' => $p->shopId, 'order_id' => $p->orderId, 'method' => $p->method->value, 'amount' => $p->amount->amount,
            'currency' => $p->amount->currency->value, 'status' => $p->status->value, 'provider_ref' => $p->providerRef, 'checkout_url' => $p->checkoutUrl,
            'qr_payload' => $p->qrPayload, 'failure_reason' => $p->failureReason, 'created_at' => Rows::stamp($p->createdAt),
            'confirmed_at' => Rows::stamp($p->confirmedAt), 'version' => $p->version,
        ]);
    }

    public function save(Payment $p): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE payments SET status = ?, provider_ref = ?, checkout_url = ?, qr_payload = ?, failure_reason = ?, confirmed_at = ?, version = version + 1 WHERE shop_id = ? AND id = ? AND version = ?',
            [$p->status->value, $p->providerRef, $p->checkoutUrl, $p->qrPayload, $p->failureReason, Rows::stamp($p->confirmedAt), $p->shopId, $p->id, $p->version],
        );
        if ($changed !== 1) {
            throw new VersionConflict('the payment was modified by someone else');
        }
        ++$p->version;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Payment
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM payments WHERE shop_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $id]);

        return $row === false ? null : $this->payment($row);
    }

    public function forOrder(string $shopId, string $orderId): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM payments WHERE shop_id = ? AND order_id = ? ORDER BY id', [$shopId, $orderId]);

        return array_map($this->payment(...), $rows);
    }

    public function search(string $shopId, ?PaymentStatus $status, ?string $after, int $limit): array
    {
        $where = 'shop_id = ?';
        $params = [$shopId];
        if ($status !== null) {
            $where .= ' AND status = ?';
            $params[] = $status->value;
        }
        if ($after !== null) {
            $where .= ' AND id < ?';
            $params[] = $after;
        }
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM payments WHERE '.$where.' ORDER BY id DESC LIMIT '.$limit, $params);

        return array_map($this->payment(...), $rows);
    }

    /** @param array<string, mixed> $row */
    private function payment(array $row): Payment
    {
        return new Payment(
            (string) $row['id'], (string) $row['shop_id'], (string) $row['order_id'], PaymentMethod::from((string) $row['method']),
            Money::of((int) $row['amount'], trim((string) $row['currency'])), Rows::time($row['created_at']), PaymentStatus::from((string) $row['status']),
            Rows::string($row['provider_ref']), Rows::string($row['checkout_url']), Rows::string($row['qr_payload']), Rows::optionalTime($row['confirmed_at']),
            Rows::string($row['failure_reason']), (int) $row['version'],
        );
    }
}
