<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\SocialPost;

interface SocialPostRepository
{
    public function get(string $shopId, string $id): ?SocialPost;

    public function add(SocialPost $post): void;

    /** @throws \Gnango\Kernel\Error\VersionConflict when it changed since it was read */
    public function save(SocialPost $post): void;

    public function delete(string $shopId, string $id): void;

    /** @return list<SocialPost> the shop's posts, newest first */
    public function search(string $shopId, int $limit): array;

    /** @return list<SocialPost> scheduled posts whose time has come, of every shop (a system unit of work) */
    public function due(\DateTimeImmutable $now, int $limit): array;
}
