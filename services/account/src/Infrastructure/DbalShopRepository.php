<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Account\Application\ShopRepository;
use Gnango\Account\Domain\Shop;

final readonly class DbalShopRepository implements ShopRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function add(Shop $shop): void
    {
        $this->connection->insert('shops', [
            'id' => $shop->id,
            'name' => $shop->name,
            'currency' => $shop->currency->value,
            'created_at' => $shop->createdAt->format('Y-m-d H:i:sP'),
        ]);
    }

    public function get(string $id): ?Shop
    {
        $row = $this->connection->fetchAssociative('SELECT id, name, currency, created_at FROM shops WHERE id = ?', [$id]);

        return $row === false
            ? null
            : Shop::restore((string) $row['id'], (string) $row['name'], (string) $row['currency'], new \DateTimeImmutable((string) $row['created_at']));
    }
}
