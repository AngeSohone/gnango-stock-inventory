<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\ShopProfile;

final readonly class LinkedAccount
{
    /** @param string $sharing SocialLogin::SHARED, SHARE_MANUAL or SHARE_NOT_NEEDED */
    public function __construct(public ShopProfile $shop, public string $sharing)
    {
    }
}
