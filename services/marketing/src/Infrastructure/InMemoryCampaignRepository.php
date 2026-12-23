<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\CampaignRepository;
use Gnango\Marketing\Domain\Campaign;

final class InMemoryCampaignRepository implements CampaignRepository
{
    /** @var array<string, Campaign> */
    private array $campaigns = [];

    public function get(string $shopId, string $id): ?Campaign
    {
        $c = $this->campaigns[$id] ?? null;

        return $c !== null && $c->shopId === $shopId ? $c : null;
    }

    public function forSupply(string $shopId, string $supplyId): ?Campaign
    {
        return $this->find($shopId, static fn (Campaign $c): bool => $c->supplyId === $supplyId);
    }

    public function forProduct(string $shopId, string $productId): ?Campaign
    {
        return $this->find($shopId, static fn (Campaign $c): bool => $c->productId === $productId);
    }

    public function forCatalog(string $shopId): ?Campaign
    {
        return $this->find($shopId, static fn (Campaign $c): bool => $c->catalog);
    }

    public function add(Campaign $campaign): void
    {
        $this->campaigns[$campaign->id] = $campaign;
    }

    public function save(Campaign $campaign): void
    {
        $this->campaigns[$campaign->id] = $campaign;
        $campaign->markSaved();
    }

    public function search(string $shopId, ?string $after, int $limit): array
    {
        $found = array_values(array_filter($this->campaigns, static fn (Campaign $c): bool => $c->shopId === $shopId && ($after === null || $c->id < $after)));
        usort($found, static fn (Campaign $a, Campaign $b): int => strcmp($b->id, $a->id));

        return array_slice($found, 0, $limit);
    }

    /** @param callable(Campaign): bool $matches */
    private function find(string $shopId, callable $matches): ?Campaign
    {
        foreach ($this->campaigns as $c) {
            if ($c->shopId === $shopId && $matches($c)) {
                return $c;
            }
        }

        return null;
    }
}
