<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\PageClient;
use Gnango\Marketing\Application\PageClientError;
use Gnango\Marketing\Domain\Network;

/**
 * Until the Meta Graph client is written (its tokens, app review and webhooks come with it), every
 * post is recorded as refused with a clear reason instead of pretending to be published.
 */
final class UnconfiguredPageClient implements PageClient
{
    public function publish(string $shopId, Network $network, string $accountId, string $text): string
    {
        throw new PageClientError('publishing on '.$network->value.' is not configured on this platform yet');
    }
}
