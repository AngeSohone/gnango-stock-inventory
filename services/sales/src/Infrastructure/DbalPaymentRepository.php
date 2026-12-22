<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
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
            'currency' => $p->amount->currency->value, 'status' => $p->status()->value, 'provider_ref' => $p->providerRef(), 'checkout_url' => $p->checkoutUrl(),
            'qr_payload' => $p->qrPayload(), 'failure_reason' => $p->failureReason(), 'created_at' => $p->createdAt->format('Y-m-d H:i:sP'),
            'confirmed_at' => $p->confirmedAt()?->format('Y-m-d H:i:sP'), 'version' => $p->version(),
        ]);
    }

    public function update(Payment $p): void
    {
        $this->connection->executeStatement(
            'UPDATE payments SET status = ?, provider_ref = ?, checkout_url = ?, qr_payload = ?, failure_reason = ?, confirmed_at = ?, version = ? WHERE shop_id = ? AND id = ?',
            [$p->status()->value, $p->providerRef(), $p->checkoutUrl(), $p->qrPayload(), $p->failureReason(), $p->confirmedAt()?->format('Y-m-d H:i:sP'), $p->version(), $p->shopId, $p->id],
        );
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Payment
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM payments WHERE shop_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $id]);

        return $row === false ? null : $this->payment($row);
    }

    public function forOrder(string $shopId, string $orderId): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM payments WHERE shop_id = ? AND order_id = ? ORDER BY created_at, id', [$shopId, $orderId]);

        return array_map($this->payment(...), $rows);
    }

    /** @param array<string, mixed> $row */
    private function payment(array $row): Payment
    {
        $text = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

        return Payment::restore(
            (string) $row['id'], (string) $row['shop_id'], (string) $row['order_id'], PaymentMethod::from((string) $row['method']),
            Money::of((int) $row['amount'], trim((string) $row['currency'])), new \DateTimeImmutable((string) $row['created_at']), PaymentStatus::from((string) $row['status']),
            $text($row['provider_ref']), $text($row['checkout_url']), $text($row['qr_payload']), $row['confirmed_at'] === null ? null : new \DateTimeImmutable((string) $row['confirmed_at']),
            $text($row['failure_reason']), (int) $row['version'],
        );
    }
}
