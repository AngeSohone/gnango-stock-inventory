<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\Versioned;

final readonly class SuspensionLifted extends ShopEvent implements Versioned
{
    /** @param string|null $by null: lifted by a payment */
    public function __construct(string $shopId, public int $version, public ?string $by)
    {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.shop.reinstated.v1';
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return ['shop_id' => $this->shopId, 'by' => $this->by];
    }
}
