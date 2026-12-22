<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Marketing\Application\PostRepository;
use Gnango\Marketing\Domain\Network;
use Gnango\Marketing\Domain\NetworkResult;
use Gnango\Marketing\Domain\PostStatus;
use Gnango\Marketing\Domain\SocialPost;

/**
 * PostgreSQL. The `shop_id` conditions are a second line: row-level security (set by the unit of work) is
 * the first, so even a forgotten WHERE can never show another shop's rows.
 */
final readonly class DbalPostRepository implements PostRepository
{
    private const COLUMNS = 'id, shop_id, text, networks, status, scheduled_at, published_at, results, created_by, created_at, version';

    public function __construct(private Connection $connection)
    {
    }

    public function save(SocialPost $post): void
    {
        $this->connection->executeStatement(
            'INSERT INTO social_posts (id, shop_id, text, networks, status, scheduled_at, published_at, results, created_by, created_at, version)
             VALUES (?, ?, ?, ?::jsonb, ?, ?, ?, ?::jsonb, ?, ?, ?)
             ON CONFLICT (id) DO UPDATE SET status = EXCLUDED.status, published_at = EXCLUDED.published_at, results = EXCLUDED.results, version = EXCLUDED.version',
            [
                $post->id,
                $post->shopId,
                $post->text,
                json_encode(array_map(static fn (Network $n): string => $n->value, $post->networks), JSON_THROW_ON_ERROR),
                $post->status()->value,
                $post->scheduledAt?->format('Y-m-d H:i:sP'),
                $post->publishedAt()?->format('Y-m-d H:i:sP'),
                json_encode(array_map(static fn (NetworkResult $r): array => $r->toArray(), $post->results()), JSON_THROW_ON_ERROR),
                $post->createdBy,
                $post->createdAt->format('Y-m-d H:i:sP'),
                $post->version(),
            ],
        );
    }

    public function get(string $shopId, string $id, bool $lock = false): ?SocialPost
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM social_posts WHERE shop_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $id]);

        return $row === false ? null : $this->post($row);
    }

    public function list(string $shopId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM social_posts WHERE shop_id = ? ORDER BY id DESC LIMIT '.$limit, [$shopId]);

        return array_map($this->post(...), $rows);
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS." FROM social_posts WHERE status = 'scheduled' AND scheduled_at <= ? ORDER BY scheduled_at LIMIT ".$limit,
            [$now->format('Y-m-d H:i:sP')],
        );

        return array_map($this->post(...), $rows);
    }

    /** @param array<string, mixed> $row */
    private function post(array $row): SocialPost
    {
        /** @var list<string> $networks */
        $networks = json_decode((string) $row['networks'], true, 8, JSON_THROW_ON_ERROR);
        /** @var list<array{network: string, post_id: ?string, error: ?string}> $results */
        $results = json_decode((string) $row['results'], true, 8, JSON_THROW_ON_ERROR);

        return SocialPost::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            (string) $row['text'],
            array_map(Network::from(...), $networks),
            PostStatus::from((string) $row['status']),
            $row['scheduled_at'] === null ? null : new \DateTimeImmutable((string) $row['scheduled_at']),
            $row['published_at'] === null ? null : new \DateTimeImmutable((string) $row['published_at']),
            array_map(static fn (array $r): NetworkResult => new NetworkResult(Network::from($r['network']), $r['post_id'], $r['error']), $results),
            $row['created_by'] === null ? null : (string) $row['created_by'],
            new \DateTimeImmutable((string) $row['created_at']),
            (int) $row['version'],
        );
    }
}
