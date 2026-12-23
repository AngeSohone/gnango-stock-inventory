<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Money\Currency;
use Gnango\Sales\Application\ShopRepository;
use Gnango\Sales\Domain\Market;
use Gnango\Sales\Domain\ShopProfile;

final readonly class DbalShopRepository implements ShopRepository
{
    private const COLUMNS = 'shop_id, name, currency, country, market, features, blocked, plan_ends_at, subscription_version, stripe_account_id, spi_merchant_id,
        delivery_fee, free_delivery_from, express_fee, tax_rate, logo, slug, manual_payments';

    public function __construct(private Connection $connection)
    {
    }

    public function lock(string $shopId): ShopProfile
    {
        $this->connection->executeStatement("INSERT INTO shop_profiles (shop_id, name) VALUES (?, '') ON CONFLICT (shop_id) DO NOTHING", [$shopId]);
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM shop_profiles WHERE shop_id = ? FOR UPDATE', [$shopId]);
        \assert($row !== false);

        return $this->shop($row);
    }

    public function get(string $shopId): ?ShopProfile
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM shop_profiles WHERE shop_id = ?', [$shopId]);

        return $row === false ? null : $this->shop($row);
    }

    public function bySlug(string $slug): ?ShopProfile
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM shop_profiles WHERE slug = ? LIMIT 1', [$slug]);

        return $row === false ? null : $this->shop($row);
    }

    public function save(ShopProfile $s): void
    {
        $values = [
            'name' => mb_substr($s->name, 0, 120), 'currency' => $s->currency?->value, 'country' => $s->country, 'market' => $s->market?->value,
            'features' => Rows::json($s->features), 'blocked' => $s->blocked ? 'true' : 'false', 'plan_ends_at' => Rows::stamp($s->planEndsAt),
            'subscription_version' => $s->subscriptionVersion, 'stripe_account_id' => $s->stripeAccountId, 'spi_merchant_id' => $s->spiMerchantId,
            'delivery_fee' => $s->deliveryFee, 'free_delivery_from' => $s->freeDeliveryFrom, 'express_fee' => $s->expressFee,
            'tax_rate' => number_format($s->taxBp / 100, 2, '.', ''), 'logo' => $s->logo, 'slug' => $s->slug,
            'manual_payments' => Rows::json((object) $s->manualPayments),
        ];
        $this->connection->executeStatement(
            'UPDATE shop_profiles SET '.implode(', ', array_map(static fn (string $k): string => $k.(in_array($k, ['features', 'manual_payments'], true) ? ' = ?::jsonb' : (in_array($k, ['blocked'], true) ? ' = ?::boolean' : ' = ?')), array_keys($values))).' WHERE shop_id = ?',
            [...array_values($values), $s->shopId],
        );
    }

    /** @param array<string, mixed> $row */
    private function shop(array $row): ShopProfile
    {
        $manual = json_decode((string) $row['manual_payments'], true, 16, \JSON_THROW_ON_ERROR);

        return new ShopProfile(
            (string) $row['shop_id'],
            (string) $row['name'],
            $row['currency'] === null ? null : Currency::from(trim((string) $row['currency'])),
            $row['country'] === null ? null : trim((string) $row['country']),
            $row['market'] === null ? null : Market::from((string) $row['market']),
            Rows::strings($row['features']),
            Rows::bool($row['blocked']),
            Rows::optionalTime($row['plan_ends_at']),
            (int) $row['subscription_version'],
            Rows::string($row['stripe_account_id']),
            Rows::string($row['spi_merchant_id']),
            (int) $row['delivery_fee'],
            $row['free_delivery_from'] === null ? null : (int) $row['free_delivery_from'],
            $row['express_fee'] === null ? null : (int) $row['express_fee'],
            (int) round((float) $row['tax_rate'] * 100),
            Rows::string($row['logo']),
            Rows::string($row['slug']),
            is_array($manual) ? $manual : [],
        );
    }
}
