<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Marketing\Application\CampaignRepository;
use Gnango\Marketing\Domain\Campaign;
use Gnango\Marketing\Domain\CampaignItem;
use Gnango\Marketing\Domain\CampaignStatus;
use Gnango\Marketing\Domain\Publication;

final readonly class DbalCampaignRepository implements CampaignRepository
{
    private const COLUMNS = 'id, shop_id, supply_id, product_id, catalog, status, items, publications, created_at, version';

    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId, string $id): ?Campaign
    {
        return $this->one('shop_id = ? AND id = ?', [$shopId, $id]);
    }

    public function forSupply(string $shopId, string $supplyId): ?Campaign
    {
        return $this->one('shop_id = ? AND supply_id = ?', [$shopId, $supplyId]);
    }

    public function forProduct(string $shopId, string $productId): ?Campaign
    {
        return $this->one('shop_id = ? AND product_id = ?', [$shopId, $productId]);
    }

    public function forCatalog(string $shopId): ?Campaign
    {
        return $this->one('shop_id = ? AND catalog', [$shopId]);
    }

    public function add(Campaign $campaign): void
    {
        $this->connection->executeStatement(
            'INSERT INTO campaigns ('.self::COLUMNS.') VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?)',
            [$campaign->id, $campaign->shopId, $campaign->supplyId, $campaign->productId, $campaign->catalog, $campaign->status()->value, self::items($campaign), self::publications($campaign), Rows::stamp($campaign->createdAt), $campaign->version()],
            [4 => \Doctrine\DBAL\ParameterType::BOOLEAN],
        );
    }

    public function save(Campaign $campaign): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE campaigns SET status = ?, items = ?::jsonb, publications = ?::jsonb, version = version + 1 WHERE shop_id = ? AND id = ? AND version = ?',
            [$campaign->status()->value, self::items($campaign), self::publications($campaign), $campaign->shopId, $campaign->id, $campaign->version()],
        );
        if ($changed === 0) {
            throw new VersionConflict('the campaign changed meanwhile');
        }
        $campaign->markSaved();
    }

    public function search(string $shopId, ?string $after, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM campaigns WHERE shop_id = ?'.($after !== null ? ' AND id < ?' : '').' ORDER BY id DESC LIMIT ?',
            $after !== null ? [$shopId, $after, $limit] : [$shopId, $limit],
        );

        return array_map(self::hydrate(...), $rows);
    }

    /** @param list<mixed> $params */
    private function one(string $where, array $params): ?Campaign
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM campaigns WHERE '.$where, $params);

        return $row === false ? null : self::hydrate($row);
    }

    private static function items(Campaign $campaign): string
    {
        return Rows::json(array_map(static fn (CampaignItem $i): array => $i->toArray(), $campaign->items));
    }

    private static function publications(Campaign $campaign): string
    {
        return Rows::json(array_map(static fn (Publication $p): array => $p->toArray(), $campaign->publications()));
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): Campaign
    {
        return Campaign::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            Rows::string($row['supply_id']),
            Rows::string($row['product_id']),
            Rows::bool($row['catalog']),
            Rows::time($row['created_at']),
            array_map(CampaignItem::fromArray(...), Rows::lines($row['items'])),
            array_map(Publication::fromArray(...), Rows::lines($row['publications'])),
            CampaignStatus::from((string) $row['status']),
            (int) $row['version'],
        );
    }
}
