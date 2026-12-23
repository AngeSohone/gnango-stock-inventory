<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\Comment;
use Gnango\Marketing\Domain\NetworkResult;
use Gnango\Marketing\Domain\ShopProfile;
use Gnango\Marketing\Domain\SocialPost;

/** The shop's own Facebook Page and Instagram account: publish, read the comments, reply. */
interface PageClient
{
    /**
     * @return list<NetworkResult>
     *
     * @throws ChannelUnavailable
     */
    public function publish(ShopProfile $shop, string $token, SocialPost $post): array;

    /**
     * @param list<string> $networks
     *
     * @return list<Comment>
     *
     * @throws ChannelUnavailable
     */
    public function comments(ShopProfile $shop, string $token, array $networks, int $limit): array;

    /**
     * @return string the id of the reply
     *
     * @throws ChannelUnavailable
     */
    public function reply(ShopProfile $shop, string $token, string $network, string $commentId, string $text): string;
}
