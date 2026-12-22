<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\Location;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Places where stock is kept (the shop, a warehouse). The first one is the default; one exists from the first use. */
final readonly class Locations
{
    public function __construct(private StockRepository $stock, private Warehouse $warehouse, private UnitOfWork $unitOfWork)
    {
    }

    public function create(Actor $actor, string $name): Location
    {
        $actor->require(Permission::LOCATIONS_MANAGE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $name): Location {
            $first = $this->stock->defaultLocation($shop) === null;
            $location = Location::create($shop, $name, $first);
            foreach ($this->stock->locations($shop) as $existing) {
                if (mb_strtolower($existing->name) === mb_strtolower($location->name)) {
                    throw new InventoryError("location '{$location->name}' already exists", 'DUPLICATE_LOCATION', 'name');
                }
            }
            $this->stock->addLocation($location);

            return $location;
        });
    }

    /** @return list<Location> the default first, then by name */
    public function list(Actor $actor): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();
        $locations = $this->unitOfWork->transactional($shop, function () use ($shop): array {
            $locations = $this->stock->locations($shop);

            return $locations === [] ? [$this->warehouse->defaultLocation($shop)] : $locations;
        });
        usort($locations, static fn (Location $a, Location $b): int => [!$a->isDefault, mb_strtolower($a->name)] <=> [!$b->isDefault, mb_strtolower($b->name)]);

        return $locations;
    }
}
