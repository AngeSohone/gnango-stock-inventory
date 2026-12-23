<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\Campaign;

interface CampaignRepository
{
    public function get(string $shopId, string $id): ?Campaign;

    public function forSupply(string $shopId, string $supplyId): ?Campaign;

    public function forProduct(string $shopId, string $productId): ?Campaign;

    public function forCatalog(string $shopId): ?Campaign;

    public function add(Campaign $campaign): void;

    /** @throws \Gnango\Kernel\Error\VersionConflict when it changed since it was read */
    public function save(Campaign $campaign): void;

    /** @return list<Campaign> newest first, ids below `$after` */
    public function search(string $shopId, ?string $after, int $limit): array;
}
