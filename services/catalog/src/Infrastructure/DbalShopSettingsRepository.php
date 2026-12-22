<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Catalog\Application\ShopSettingsRepository;

final readonly class DbalShopSettingsRepository implements ShopSettingsRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function save(string $shopId, string $name, string $currency, ?string $taxRate = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO shop_settings (shop_id, name, currency, tax_rate) VALUES (?, ?, ?, coalesce(?::numeric, 0))
             ON CONFLICT (shop_id) DO UPDATE SET name = EXCLUDED.name, currency = EXCLUDED.currency, tax_rate = CASE WHEN ?::numeric IS NULL THEN shop_settings.tax_rate ELSE EXCLUDED.tax_rate END',
            [$shopId, $name, $currency, $taxRate, $taxRate],
        );
    }

    public function get(string $shopId): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT name, currency FROM shop_settings WHERE shop_id = ?', [$shopId]);

        return $row === false ? null : ['name' => (string) $row['name'], 'currency' => (string) $row['currency']];
    }
}
