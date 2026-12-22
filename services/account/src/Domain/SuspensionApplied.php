<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\Versioned;

/** An administrator suspended the shop (an expired plan blocks it without an event: see the status). */
final readonly class SuspensionApplied extends ShopEvent implements Versioned
{
    public function __construct(string $shopId, public int $version, public SuspensionReason $reason, public ?string $note, public string $by)
    {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.shop.suspended.v1';
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return ['shop_id' => $this->shopId, 'reason' => $this->reason->value, 'note' => $this->note, 'by' => $this->by];
    }
}
