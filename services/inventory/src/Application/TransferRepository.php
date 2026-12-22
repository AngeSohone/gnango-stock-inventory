<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\Transfer;

interface TransferRepository
{
    public function add(Transfer $transfer): void;

    /** @return list<Transfer> newest first */
    public function search(string $shopId, ?string $after, int $limit): array;
}
