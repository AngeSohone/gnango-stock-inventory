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

    public function save(string $shopId, string $name, string $currency): void
    {
        $this->connection->executeStatement(
            'INSERT INTO shop_settings (shop_id, name, currency) VALUES (?, ?, ?)
             ON CONFLICT (shop_id) DO UPDATE SET name = EXCLUDED.name, currency = EXCLUDED.currency',
            [$shopId, $name, $currency],
        );
    }

    public function get(string $shopId): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT name, currency FROM shop_settings WHERE shop_id = ?', [$shopId]);

        return $row === false ? null : ['name' => (string) $row['name'], 'currency' => (string) $row['currency']];
    }
}
