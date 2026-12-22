<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Gnango\Catalog\Application\ProviderRepository;
use Gnango\Catalog\Domain\Provider;
use Gnango\Kernel\Error\VersionConflict;

final readonly class DbalProviderRepository implements ProviderRepository
{
    private const TEXT = ['name', 'contact_name', 'phone', 'email', 'address', 'payment_terms', 'notes'];
    private const FUZZY = 0.4;

    public function __construct(private Connection $connection)
    {
    }

    public function add(Provider $provider): void
    {
        $this->connection->executeStatement(
            'INSERT INTO providers (id, shop_id, name, contact_name, phone, email, address, payment_terms, notes, lead_time_days, active, version) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$provider->id, $provider->shopId, ...$this->values($provider), $provider->leadTimeDays(), $provider->active(), $provider->version()],
            [10 => ParameterType::BOOLEAN],
        );
    }

    public function update(Provider $provider): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE providers SET name = ?, contact_name = ?, phone = ?, email = ?, address = ?, payment_terms = ?, notes = ?, lead_time_days = ?, active = ?, version = ? WHERE id = ? AND shop_id = ? AND version = ?',
            [...$this->values($provider), $provider->leadTimeDays(), $provider->active(), $provider->version(), $provider->id, $provider->shopId, $provider->version() - 1],
            [8 => ParameterType::BOOLEAN],
        );
        if ($changed === 0) {
            throw new VersionConflict('the resource was modified by someone else');
        }
    }

    public function get(string $shopId, string $id): ?Provider
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM providers WHERE id = ? AND shop_id = ?', [$id, $shopId]);

        return $row === false ? null : $this->hydrate($row);
    }

    public function search(string $shopId, ?string $query, ?string $after, int $limit): array
    {
        $term = trim((string) $query);
        if ($term === '') {
            $rows = $this->connection->fetchAllAssociative('SELECT * FROM providers WHERE shop_id = :shop'.($after === null ? '' : ' AND id > :after').' ORDER BY id LIMIT :limit', ['shop' => $shopId, 'after' => $after, 'limit' => $limit] + [], ['limit' => ParameterType::INTEGER]);

            return array_map($this->hydrate(...), $rows);
        }
        $words = array_slice(preg_match_all('/[\p{L}\p{N}_]+/u', mb_strtolower($term), $m) > 0 ? $m[0] : [], 0, 8);
        $similarity = "word_similarity(gnango_unaccent(lower(:q)), gnango_unaccent(lower(concat_ws(' ', name, contact_name))))";
        $tsquery = "to_tsquery('simple'::regconfig, gnango_unaccent(:tsq))";
        $match = $words === [] ? "{$similarity} >= ".self::FUZZY : "(search @@ {$tsquery} OR {$similarity} >= ".self::FUZZY.')';
        $rank = $words === [] ? $similarity : "greatest(ts_rank(search, {$tsquery}), {$similarity})";
        $params = ['shop' => $shopId, 'q' => $term, 'limit' => $limit] + ($words === [] ? [] : ['tsq' => implode(' & ', array_map(static fn (string $w): string => $w.':*', $words))]);
        $rows = $this->connection->fetchAllAssociative("SELECT * FROM providers WHERE shop_id = :shop AND {$match} ORDER BY {$rank} DESC, id LIMIT :limit", $params, ['limit' => ParameterType::INTEGER]);

        return array_map($this->hydrate(...), $rows);
    }

    /** @return list<?string> */
    private function values(Provider $provider): array
    {
        return array_map(static fn (string $k): ?string => $provider->text()[$k] ?? null, self::TEXT);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Provider
    {
        $text = [];
        foreach (self::TEXT as $key) {
            $text[$key] = $row[$key] === null ? null : (string) $row[$key];
        }

        return Provider::restore((string) $row['id'], (string) $row['shop_id'], $text, (int) $row['lead_time_days'], (bool) $row['active'], (int) $row['version']);
    }
}
