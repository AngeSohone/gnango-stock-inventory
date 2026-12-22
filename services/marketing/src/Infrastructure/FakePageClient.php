<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\PageClient;
use Gnango\Marketing\Application\PageClientError;
use Gnango\Marketing\Domain\Network;

/** Tests: remembers what was sent, and refuses the networks it was told to. */
final class FakePageClient implements PageClient
{
    /** @var list<array{shop: string, network: string, account: string, text: string}> */
    public array $sent = [];
    /** @var list<Network> */
    public array $refuse = [];

    public function publish(string $shopId, Network $network, string $accountId, string $text): string
    {
        if (in_array($network, $this->refuse, true)) {
            throw new PageClientError('the network refused the post');
        }
        $this->sent[] = ['shop' => $shopId, 'network' => $network->value, 'account' => $accountId, 'text' => $text];

        return $network->value.'_'.count($this->sent);
    }
}
