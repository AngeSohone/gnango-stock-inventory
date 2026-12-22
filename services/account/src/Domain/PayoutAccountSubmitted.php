<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\Versioned;

/** An owner entered the account the shop is paid on: never the whole identifier, only a masked hint. */
final readonly class PayoutAccountSubmitted extends ShopEvent implements Versioned
{
    public function __construct(string $shopId, public int $version, public string $provider, public string $accountHint, public string $by)
    {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.payout_account.submitted.v1';
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return ['shop_id' => $this->shopId, 'provider' => $this->provider, 'account_hint' => $this->accountHint, 'by' => $this->by];
    }
}
