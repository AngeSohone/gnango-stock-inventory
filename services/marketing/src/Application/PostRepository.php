<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\SocialPost;

interface PostRepository
{
    /** Inserts or updates the post. */
    public function save(SocialPost $post): void;

    /** `$lock` holds the row until the end of the transaction: two workers never publish the same post. */
    public function get(string $shopId, string $id, bool $lock = false): ?SocialPost;

    /** @return list<SocialPost> newest first */
    public function list(string $shopId, int $limit): array;

    /**
     * Scheduled posts whose time has come, across all shops (a platform-level read).
     *
     * @return list<SocialPost>
     */
    public function due(\DateTimeImmutable $now, int $limit): array;
}
