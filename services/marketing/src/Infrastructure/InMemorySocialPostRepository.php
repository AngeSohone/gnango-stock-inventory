<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\SocialPostRepository;
use Gnango\Marketing\Domain\PostStatus;
use Gnango\Marketing\Domain\SocialPost;

final class InMemorySocialPostRepository implements SocialPostRepository
{
    /** @var array<string, SocialPost> */
    private array $posts = [];

    public function get(string $shopId, string $id): ?SocialPost
    {
        $p = $this->posts[$id] ?? null;

        return $p !== null && $p->shopId === $shopId ? $p : null;
    }

    public function add(SocialPost $post): void
    {
        $this->posts[$post->id] = $post;
    }

    public function save(SocialPost $post): void
    {
        $this->posts[$post->id] = $post;
        $post->markSaved();
    }

    public function delete(string $shopId, string $id): void
    {
        if ($this->get($shopId, $id) !== null) {
            unset($this->posts[$id]);
        }
    }

    public function search(string $shopId, int $limit): array
    {
        $found = array_values(array_filter($this->posts, static fn (SocialPost $p): bool => $p->shopId === $shopId));
        usort($found, static fn (SocialPost $a, SocialPost $b): int => strcmp($b->id, $a->id));

        return array_slice($found, 0, $limit);
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        $found = array_values(array_filter($this->posts, static fn (SocialPost $p): bool => $p->status() === PostStatus::SCHEDULED && $p->scheduledAt !== null && $p->scheduledAt <= $now));
        usort($found, static fn (SocialPost $a, SocialPost $b): int => $a->scheduledAt <=> $b->scheduledAt);

        return array_slice($found, 0, $limit);
    }
}
