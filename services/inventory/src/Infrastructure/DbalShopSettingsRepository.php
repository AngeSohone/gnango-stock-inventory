<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Gnango\Inventory\Application\ShopSettingsRepository;
use Gnango\Inventory\Domain\ShopSettings;
use Gnango\Kernel\Money\Currency;

final readonly class DbalShopSettingsRepository implements ShopSettingsRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId): ?ShopSettings
    {
        $row = $this->connection->fetchAssociative('SELECT shop_id, currency, allow_negative_stock FROM shop_settings WHERE shop_id = ?', [$shopId]);

        return $row === false ? null : new ShopSettings((string) $row['shop_id'], Currency::from(trim((string) $row['currency'])), Rows::bool($row['allow_negative_stock']));
    }

    public function save(ShopSettings $settings): void
    {
        $this->connection->executeStatement(
            'INSERT INTO shop_settings (shop_id, currency, allow_negative_stock) VALUES (?, ?, ?)
             ON CONFLICT (shop_id) DO UPDATE SET currency = EXCLUDED.currency, allow_negative_stock = EXCLUDED.allow_negative_stock',
            [$settings->shopId, $settings->currency->value, $settings->allowNegativeStock],
            [2 => ParameterType::BOOLEAN],
        );
    }
}
