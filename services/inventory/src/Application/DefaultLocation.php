<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\Location;

/** The shop's default location, created on first use. */
final readonly class DefaultLocation
{
    public const NAME = 'Boutique';

    public function __construct(private StockRepository $stock)
    {
    }

    public function for(string $shopId): Location
    {
        $location = $this->stock->defaultLocation($shopId);
        if ($location === null) {
            $this->stock->addLocation(Location::create($shopId, self::NAME, true));
            $location = $this->stock->defaultLocation($shopId) ?? throw new \LogicException('the default location was just created');
        }

        return $location;
    }
}
