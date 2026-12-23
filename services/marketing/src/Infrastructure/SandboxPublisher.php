<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\Post;
use Gnango\Marketing\Application\PublishResult;
use Gnango\Marketing\Application\SocialPublisher;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\ShopProfile;

/** Dev: accepts every valid product and returns fake ids; nothing leaves Gnango. */
final class SandboxPublisher implements SocialPublisher
{
    /** @var list<array{Channel, string, list<Post>}> */
    public array $sent = [];

    public function needsShopToken(): bool
    {
        return false;
    }

    public function sandbox(): bool
    {
        return true;
    }

    public function publish(Channel $channel, string $targetId, ShopProfile $shop, array $posts): PublishResult
    {
        $this->sent[] = [$channel, $targetId, $posts];
        $published = [];
        foreach ($posts as $post) {
            $published[$post->item->variantId] = "sandbox-{$channel->value}-".substr($post->item->variantId, -8);
        }

        return new PublishResult($published);
    }
}
