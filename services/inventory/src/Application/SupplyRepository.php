<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\Supply;
use Gnango\Inventory\Domain\SupplyStatus;

interface SupplyRepository
{
    public function get(string $shopId, string $id, bool $lock = false): ?Supply;

    public function add(Supply $supply): void;

    /** @throws \Gnango\Kernel\Error\VersionConflict when someone else saved it since it was read */
    public function update(Supply $supply): void;

    /** @return list<Supply> newest first */
    public function search(string $shopId, ?SupplyStatus $status, ?string $providerId, ?string $after, int $limit): array;

    /** @return list<Supply> received (fully or partly) with `$start <= received_at < $end` */
    public function receivedBetween(string $shopId, \DateTimeImmutable $start, \DateTimeImmutable $end): array;
}
