<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Marketing\Application\ProfileRepository;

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

    public function known(string $shopId): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM shop_profiles WHERE shop_id = ?', [$shopId]) !== false;
    }

    public function connectPage(string $shopId, string $pageId, string $pageName, ?string $instagramId, ?string $instagramName): void
    {
        $this->connection->executeStatement(
            'UPDATE shop_profiles SET page_id = ?, page_name = ?, instagram_id = ?, instagram_name = ? WHERE shop_id = ?',
            [$pageId, $pageName, $instagramId, $instagramName, $shopId],
        );
    }

    public function page(string $shopId): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT page_id, page_name, instagram_id, instagram_name FROM shop_profiles WHERE shop_id = ?', [$shopId]);
        if ($row === false || $row['page_id'] === null) {
            return null;
        }

        return [
            'page_id' => (string) $row['page_id'],
            'page_name' => (string) $row['page_name'],
            'instagram_id' => $row['instagram_id'] === null ? null : (string) $row['instagram_id'],
            'instagram_name' => $row['instagram_name'] === null ? null : (string) $row['instagram_name'],
        ];
    }
}
