<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\Network;

/** The network's API (Meta Graph for Facebook and Instagram). */
interface PageClient
{
    /**
     * @return string the id the network gave the post
     *
     * @throws PageClientError when the network refuses or cannot be reached
     */
    public function publish(string $shopId, Network $network, string $accountId, string $text): string;
}
