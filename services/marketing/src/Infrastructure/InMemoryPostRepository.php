<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\PostRepository;
use Gnango\Marketing\Domain\SocialPost;

final class InMemoryPostRepository implements PostRepository
{
    /** @var array<string, SocialPost> */
    private array $posts = [];

    public function save(SocialPost $post): void
    {
        $this->posts[$post->id] = $post;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?SocialPost
    {
        $post = $this->posts[$id] ?? null;

        return $post !== null && $post->shopId === $shopId ? $post : null;
    }

    public function list(string $shopId, int $limit): array
    {
        $mine = array_values(array_filter($this->posts, static fn (SocialPost $p): bool => $p->shopId === $shopId));
        usort($mine, static fn (SocialPost $a, SocialPost $b): int => $b->id <=> $a->id);

        return array_slice($mine, 0, $limit);
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        $due = array_values(array_filter($this->posts, static fn (SocialPost $p): bool => $p->isDue($now)));

        return array_slice($due, 0, $limit);
    }
}
