<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Marketing\Application\SocialPostRepository;
use Gnango\Marketing\Domain\NetworkResult;
use Gnango\Marketing\Domain\PostStatus;
use Gnango\Marketing\Domain\SocialPost;

final readonly class DbalSocialPostRepository implements SocialPostRepository
{
    private const COLUMNS = 'id, shop_id, text, images, networks, link, product_id, status, scheduled_at, published_at, results, created_by, created_at, version';

    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId, string $id): ?SocialPost
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM social_posts WHERE shop_id = ? AND id = ?', [$shopId, $id]);

        return $row === false ? null : self::hydrate($row);
    }

    public function add(SocialPost $post): void
    {
        $this->connection->executeStatement(
            'INSERT INTO social_posts ('.self::COLUMNS.') VALUES (?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?)',
            [$post->id, $post->shopId, $post->text, Rows::json($post->images), Rows::json($post->networks), $post->link, $post->productId, $post->status()->value, Rows::stamp($post->scheduledAt), Rows::stamp($post->publishedAt()), self::results($post), $post->createdBy, Rows::stamp($post->createdAt), $post->version()],
        );
    }

    public function save(SocialPost $post): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE social_posts SET text = ?, images = ?::jsonb, networks = ?::jsonb, link = ?, status = ?, scheduled_at = ?, published_at = ?, results = ?::jsonb, version = version + 1
             WHERE shop_id = ? AND id = ? AND version = ?',
            [$post->text, Rows::json($post->images), Rows::json($post->networks), $post->link, $post->status()->value, Rows::stamp($post->scheduledAt), Rows::stamp($post->publishedAt()), self::results($post), $post->shopId, $post->id, $post->version()],
        );
        if ($changed === 0) {
            throw new VersionConflict('the post changed meanwhile');
        }
        $post->markSaved();
    }

    public function delete(string $shopId, string $id): void
    {
        $this->connection->executeStatement('DELETE FROM social_posts WHERE shop_id = ? AND id = ?', [$shopId, $id]);
    }

    public function search(string $shopId, int $limit): array
    {
        return array_map(self::hydrate(...), $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM social_posts WHERE shop_id = ? ORDER BY id DESC LIMIT ?', [$shopId, $limit]));
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        return array_map(self::hydrate(...), $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS." FROM social_posts WHERE status = 'scheduled' AND scheduled_at <= ? ORDER BY scheduled_at LIMIT ?", [Rows::stamp($now), $limit]));
    }

    private static function results(SocialPost $post): string
    {
        return Rows::json(array_map(static fn (NetworkResult $r): array => $r->toArray(), $post->results()));
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): SocialPost
    {
        return SocialPost::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            (string) $row['text'],
            Rows::strings($row['images']),
            Rows::strings($row['networks']),
            Rows::time($row['created_at']),
            Rows::string($row['created_by']),
            Rows::string($row['link']),
            Rows::string($row['product_id']),
            PostStatus::from((string) $row['status']),
            Rows::optionalTime($row['scheduled_at']),
            Rows::optionalTime($row['published_at']),
            array_map(NetworkResult::fromArray(...), Rows::lines($row['results'])),
            (int) $row['version'],
        );
    }
}
