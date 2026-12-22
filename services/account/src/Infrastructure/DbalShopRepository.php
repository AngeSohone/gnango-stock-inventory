<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Account\Application\ShopRepository;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\SubscriptionStatus;

final readonly class DbalShopRepository implements ShopRepository
{
    public function __construct(private Connection $connection)
    {
    }

    private const COLUMNS = 'id, name, currency, created_at, plan, status, ends_at, subscription_version, stripe_account_id, spi_merchant_id, paypal_merchant_id';

    public function add(Shop $shop): void
    {
        $this->connection->insert('shops', [
            'id' => $shop->id,
            'name' => $shop->name,
            'currency' => $shop->currency->value,
            'created_at' => $shop->createdAt->format('Y-m-d H:i:sP'),
        ] + $this->subscription($shop));
    }

    public function update(Shop $shop): void
    {
        $values = $this->subscription($shop);
        $this->connection->executeStatement(
            'UPDATE shops SET '.implode(', ', array_map(static fn (string $k): string => $k.' = ?', array_keys($values))).' WHERE id = ?',
            [...array_values($values), $shop->id],
        );
    }

    public function get(string $id, bool $lock = false): ?Shop
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM shops WHERE id = ?'.($lock ? ' FOR UPDATE' : ''), [$id]);
        $text = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

        return $row === false
            ? null
            : Shop::restore(
                (string) $row['id'],
                (string) $row['name'],
                trim((string) $row['currency']),
                new \DateTimeImmutable((string) $row['created_at']),
                Plan::from((string) $row['plan']),
                SubscriptionStatus::from((string) $row['status']),
                $row['ends_at'] === null ? null : new \DateTimeImmutable((string) $row['ends_at']),
                (int) $row['subscription_version'],
                $text($row['stripe_account_id']),
                $text($row['spi_merchant_id']),
                $text($row['paypal_merchant_id']),
            );
    }

    /** @return array<string, mixed> */
    private function subscription(Shop $shop): array
    {
        return [
            'plan' => $shop->plan()->value,
            'status' => $shop->status()->value,
            'ends_at' => $shop->endsAt()?->format('Y-m-d H:i:sP'),
            'subscription_version' => $shop->subscriptionVersion(),
            'stripe_account_id' => $shop->stripeAccountId(),
            'spi_merchant_id' => $shop->spiMerchantId(),
            'paypal_merchant_id' => $shop->paypalMerchantId(),
        ];
    }
}
