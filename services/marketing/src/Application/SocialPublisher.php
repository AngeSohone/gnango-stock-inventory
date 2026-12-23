<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\ShopProfile;

/** Adapter per channel (Meta catalogue API, TikTok Shop API, or the dev sandbox). */
interface SocialPublisher
{
    /** Publishing needs the shop's own sign-in token on file. */
    public function needsShopToken(): bool;

    /** Dev: nothing is really published. */
    public function sandbox(): bool;

    /**
     * @param list<Post> $posts
     *
     * @throws ChannelUnavailable
     */
    public function publish(Channel $channel, string $targetId, ShopProfile $shop, array $posts): PublishResult;
}
