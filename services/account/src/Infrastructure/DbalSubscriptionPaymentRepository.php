<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Account\Application\SubscriptionPaymentRepository;
use Gnango\Account\Domain\PaymentMethod;
use Gnango\Account\Domain\PaymentStatus;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\SubscriptionPayment;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

final readonly class DbalSubscriptionPaymentRepository implements SubscriptionPaymentRepository
{
    private const COLUMNS = 'id, shop_id, plan, months, amount_minor, currency, method, status, created_at, created_by, reference, provider_ref, checkout_url, paid_at, version';

    public function __construct(private Connection $connection)
    {
    }

    public function add(SubscriptionPayment $p): void
    {
        $this->connection->insert('subscription_payments', [
            'id' => $p->id,
            'shop_id' => $p->shopId,
            'plan' => $p->plan->value,
            'months' => $p->months,
            'amount_minor' => $p->amount->amount,
            'currency' => $p->amount->currency->value,
            'method' => $p->method->value,
            'status' => $p->status()->value,
            'created_at' => $p->createdAt->format('Y-m-d H:i:sP'),
            'created_by' => $p->createdBy,
            'reference' => $p->reference,
            'provider_ref' => $p->providerRef(),
            'checkout_url' => $p->checkoutUrl(),
            'paid_at' => $p->paidAt()?->format('Y-m-d H:i:sP'),
            'version' => $p->version(),
        ]);
    }

    public function get(string $id, bool $lock = false): ?SubscriptionPayment
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM subscription_payments WHERE id = ?'.($lock ? ' FOR UPDATE' : ''), [$id]);

        return $row === false ? null : $this->build($row);
    }

    public function save(SubscriptionPayment $p): void
    {
        $this->connection->executeStatement(
            'UPDATE subscription_payments SET status = ?, provider_ref = ?, checkout_url = ?, paid_at = ?, version = ? WHERE id = ?',
            [$p->status()->value, $p->providerRef(), $p->checkoutUrl(), $p->paidAt()?->format('Y-m-d H:i:sP'), $p->version(), $p->id],
        );
    }

    public function forShop(string $shopId): array
    {
        return array_map($this->build(...), $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM subscription_payments WHERE shop_id = ? ORDER BY created_at DESC, id DESC', [$shopId]));
    }

    public function paidBetween(\DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        return array_map($this->build(...), $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS." FROM subscription_payments WHERE status = 'paid' AND paid_at >= ? AND paid_at < ? ORDER BY paid_at, id",
            [$from->format('Y-m-d H:i:sP'), $until->format('Y-m-d H:i:sP')],
        ));
    }

    /** @param array<string, mixed> $row */
    private function build(array $row): SubscriptionPayment
    {
        return SubscriptionPayment::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            Plan::from((string) $row['plan']),
            (int) $row['months'],
            new Money((int) $row['amount_minor'], Currency::from(trim((string) $row['currency']))),
            PaymentMethod::from((string) $row['method']),
            PaymentStatus::from((string) $row['status']),
            new \DateTimeImmutable((string) $row['created_at']),
            (string) $row['created_by'],
            $row['reference'] === null ? null : (string) $row['reference'],
            $row['provider_ref'] === null ? null : (string) $row['provider_ref'],
            $row['checkout_url'] === null ? null : (string) $row['checkout_url'],
            $row['paid_at'] === null ? null : new \DateTimeImmutable((string) $row['paid_at']),
            (int) $row['version'],
        );
    }
}
