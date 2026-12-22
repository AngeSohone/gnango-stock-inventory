<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Money\Currency;
use Gnango\Sales\Application\ProfileRepository;
use Gnango\Sales\Domain\ShopProfile;

final readonly class DbalProfileRepository implements ProfileRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function save(string $shopId, string $name, string $currency): void
    {
        $this->connection->executeStatement(
            'INSERT INTO shop_profiles (shop_id, name, currency) VALUES (?, ?, ?)
             ON CONFLICT (shop_id) DO UPDATE SET name = EXCLUDED.name, currency = EXCLUDED.currency',
            [$shopId, $name, $currency],
        );
    }

    public function get(string $shopId): ?ShopProfile
    {
        $row = $this->connection->fetchAssociative(
            'SELECT shop_id, name, currency, tax_bp, delivery_fee, free_delivery_from, express_fee, paypal, bank, stripe_account_id, paypal_merchant_id, spi_merchant_id, features, plan_blocked, subscription_version, profile_version FROM shop_profiles WHERE shop_id = ?',
            [$shopId],
        );
        if ($row === false) {
            return null;
        }
        /** @var array{holder?: string, account?: string, bic?: string}|null $bank */
        $bank = $row['bank'] === null ? null : json_decode((string) $row['bank'], true, 8, JSON_THROW_ON_ERROR);

        /** @var list<string>|null $features */
        $features = $row['features'] === null ? null : json_decode((string) $row['features'], true, 4, JSON_THROW_ON_ERROR);

        return new ShopProfile(
            (string) $row['shop_id'],
            (string) $row['name'],
            Currency::from(trim((string) $row['currency'])),
            (int) $row['tax_bp'],
            (int) $row['delivery_fee'],
            $row['free_delivery_from'] === null ? null : (int) $row['free_delivery_from'],
            $row['express_fee'] === null ? null : (int) $row['express_fee'],
            $row['paypal'] === null ? null : (string) $row['paypal'],
            $bank,
            $row['stripe_account_id'] === null ? null : (string) $row['stripe_account_id'],
            $row['paypal_merchant_id'] === null ? null : (string) $row['paypal_merchant_id'],
            $row['spi_merchant_id'] === null ? null : (string) $row['spi_merchant_id'],
            $features,
            (bool) $row['plan_blocked'],
            (int) $row['subscription_version'],
            (int) $row['profile_version'],
        );
    }

    public function updateBilling(ShopProfile $p): void
    {
        $this->connection->executeStatement(
            'UPDATE shop_profiles SET stripe_account_id = ?, paypal_merchant_id = ?, spi_merchant_id = ?, features = ?::jsonb, plan_blocked = ?::boolean, subscription_version = ? WHERE shop_id = ?',
            [$p->stripeAccountId, $p->paypalMerchantId, $p->spiMerchantId, $p->features === null ? null : json_encode($p->features, JSON_THROW_ON_ERROR), $p->blocked ? 'true' : 'false', $p->subscriptionVersion, $p->shopId],
        );
    }

    public function updateSettings(ShopProfile $p): void
    {
        $this->connection->executeStatement(
            'UPDATE shop_profiles SET tax_bp = ?, delivery_fee = ?, free_delivery_from = ?, express_fee = ?, paypal = ?, bank = ?::jsonb WHERE shop_id = ?',
            [$p->taxBp, $p->deliveryFee, $p->freeDeliveryFrom, $p->expressFee, $p->paypal, $p->bank === null ? null : json_encode($p->bank, JSON_THROW_ON_ERROR), $p->shopId],
        );
    }

    public function updateFromAccount(ShopProfile $p): void
    {
        $this->connection->executeStatement(
            'UPDATE shop_profiles SET name = ?, currency = ?, tax_bp = ?, delivery_fee = ?, free_delivery_from = ?, express_fee = ?, paypal = ?, bank = ?::jsonb, profile_version = ? WHERE shop_id = ?',
            [$p->name, $p->currency->value, $p->taxBp, $p->deliveryFee, $p->freeDeliveryFrom, $p->expressFee, $p->paypal, $p->bank === null ? null : json_encode($p->bank, JSON_THROW_ON_ERROR), $p->profileVersion, $p->shopId],
        );
    }
}
