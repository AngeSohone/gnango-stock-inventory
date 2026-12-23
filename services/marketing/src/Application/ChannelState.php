<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\ShopProfile;

final readonly class ChannelState
{
    public function __construct(
        public Channel $channel,
        public bool $included, // in the shop's plan
        public bool $linked, // an account id is on file
        public bool $available, // the platform can publish there (credentials / adapter)
        public bool $sandbox,
    ) {
    }

    /** @return list<self> */
    public static function all(?ShopProfile $shop, Publishers $publishers): array
    {
        $states = [];
        foreach (Channel::cases() as $channel) {
            $publisher = $publishers->get($channel);
            $states[] = new self(
                $channel,
                $shop?->includes($channel) ?? false,
                ($shop?->target($channel) ?? '') !== '',
                $publisher !== null && (!$publisher->needsShopToken() || ($shop?->hasTokenFor($channel) ?? false)),
                $publisher?->sandbox() ?? false,
            );
        }

        return $states;
    }
}
