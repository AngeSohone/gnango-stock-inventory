<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\AvailabilityRepository;

final class InMemoryAvailabilityRepository implements AvailabilityRepository
{
    /** @var array<string, array{shop: string, variant: string, available: int, version: int}> by variant and location */
    private array $rows = [];

    public function set(string $shopId, string $variantId, string $locationId, int $available, int $version): void
    {
        $key = $variantId.'|'.$locationId;
        if ($version > 0 && isset($this->rows[$key]) && $this->rows[$key]['version'] > $version) {
            return;
        }
        $this->rows[$key] = ['shop' => $shopId, 'variant' => $variantId, 'available' => $available, 'version' => $version];
    }

    public function available(string $shopId, array $variantIds): array
    {
        $found = [];
        foreach ($this->rows as $row) {
            if ($row['shop'] === $shopId && in_array($row['variant'], $variantIds, true)) {
                $found[$row['variant']] = ($found[$row['variant']] ?? 0) + $row['available'];
            }
        }

        return $found;
    }
}
