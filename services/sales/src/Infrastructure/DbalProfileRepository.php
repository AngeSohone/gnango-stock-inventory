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
            'SELECT shop_id, name, currency, tax_bp, delivery_fee, free_delivery_from, express_fee, paypal, bank FROM shop_profiles WHERE shop_id = ?',
            [$shopId],
        );
        if ($row === false) {
            return null;
        }
        /** @var array{holder?: string, account?: string, bic?: string}|null $bank */
        $bank = $row['bank'] === null ? null : json_decode((string) $row['bank'], true, 8, JSON_THROW_ON_ERROR);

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
        );
    }

    public function updateSettings(ShopProfile $p): void
    {
        $this->connection->executeStatement(
            'UPDATE shop_profiles SET tax_bp = ?, delivery_fee = ?, free_delivery_from = ?, express_fee = ?, paypal = ?, bank = ?::jsonb WHERE shop_id = ?',
            [$p->taxBp, $p->deliveryFee, $p->freeDeliveryFrom, $p->expressFee, $p->paypal, $p->bank === null ? null : json_encode($p->bank, JSON_THROW_ON_ERROR), $p->shopId],
        );
    }
}
