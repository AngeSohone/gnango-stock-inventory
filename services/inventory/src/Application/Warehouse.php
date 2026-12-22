<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\Location;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Kernel\Error\NotFound;

/** Small helpers every stock operation needs: the default location (created on first use) and the stock line of a variant. */
final readonly class Warehouse
{
    public const DEFAULT_LOCATION = 'Boutique';
    public const MAX_PAGE = 201;

    public function __construct(private StockRepository $stock, private VariantRefRepository $variants, private ShopSettingsRepository $settings)
    {
    }

    public function defaultLocation(string $shop): Location
    {
        $location = $this->stock->defaultLocation($shop);
        if ($location === null) {
            $this->stock->addLocation(Location::create($shop, self::DEFAULT_LOCATION, true));
            $location = $this->stock->defaultLocation($shop) ?? throw new \LogicException('the default location was just created');
        }

        return $location;
    }

    /** The given location, or the default one. */
    public function location(string $shop, ?string $id): Location
    {
        return $id === null ? $this->defaultLocation($shop) : ($this->stock->location($shop, $id) ?? throw new NotFound('location not found'));
    }

    /** The stock line (locked), or a new one that is saved with its first movement. */
    public function item(string $shop, string $variantId, string $locationId, string $label = ''): StockItem
    {
        $item = $this->stock->item($shop, $variantId, $locationId, lock: true);
        if ($item !== null) {
            return $item;
        }
        $ref = $this->variants->find($shop, $variantId);

        return StockItem::open($shop, $variantId, $locationId, $ref->label ?? $label, $ref->minStock ?? 0, $ref?->categoryId);
    }

    public function allowNegative(string $shop): bool
    {
        return $this->settings->get($shop)->allowNegativeStock ?? false;
    }

    public static function page(int $limit): int
    {
        return max(1, min($limit, self::MAX_PAGE));
    }
}
