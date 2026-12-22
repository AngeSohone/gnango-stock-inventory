<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\CountStatus;
use Gnango\Inventory\Domain\StockCount;

interface CountRepository
{
    public function get(string $shopId, string $id, bool $lock = false): ?StockCount;

    public function add(StockCount $count): void;

    public function update(StockCount $count): void;

    /** @return list<StockCount> newest first */
    public function search(string $shopId, ?CountStatus $status, ?string $after, int $limit): array;
}
