<?php

declare(strict_types=1);

namespace Gnango\Inventory\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Inventory\Application\Counts;
use Gnango\Inventory\Application\ExpireReservations;
use Gnango\Inventory\Application\Locations;
use Gnango\Inventory\Application\OnOpeningStock;
use Gnango\Inventory\Application\OnOrderCancelled;
use Gnango\Inventory\Application\OnOrderHoldExtended;
use Gnango\Inventory\Application\OnOrderPaid;
use Gnango\Inventory\Application\OnOrderPlaced;
use Gnango\Inventory\Application\OnOrderRefunded;
use Gnango\Inventory\Application\OnProductChanged;
use Gnango\Inventory\Application\OnShopChanged;
use Gnango\Inventory\Application\ReservationDesk;
use Gnango\Inventory\Application\Reservations;
use Gnango\Inventory\Application\Stock;
use Gnango\Inventory\Application\Supplies;
use Gnango\Inventory\Application\Transfers;
use Gnango\Inventory\Application\Warehouse;
use Gnango\Inventory\Infrastructure\DbalCountRepository;
use Gnango\Inventory\Infrastructure\DbalIdempotencyStore;
use Gnango\Inventory\Infrastructure\DbalReservationRepository;
use Gnango\Inventory\Infrastructure\DbalShopSettingsRepository;
use Gnango\Inventory\Infrastructure\DbalStockRepository;
use Gnango\Inventory\Infrastructure\DbalSupplyRepository;
use Gnango\Inventory\Infrastructure\DbalTransferRepository;
use Gnango\Inventory\Infrastructure\DbalVariantRefRepository;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;

/** The inventory service assembled over PostgreSQL, for the tests that run without the framework container. */
final class Wiring
{
    public readonly DbalUnitOfWork $uow;
    public readonly DbalStockRepository $stockRepository;
    public readonly DbalVariantRefRepository $variants;
    public readonly DbalShopSettingsRepository $settings;
    public readonly DbalSupplyRepository $supplyRepository;
    public readonly DbalReservationRepository $reservationRepository;
    public readonly Warehouse $warehouse;
    public readonly ReservationDesk $desk;
    public readonly Stock $stock;
    public readonly Locations $locations;
    public readonly Supplies $supplies;
    public readonly Reservations $reservations;
    public readonly Transfers $transfers;
    public readonly Counts $counts;
    public readonly ExpireReservations $expire;
    public readonly OutboxEventBus $events;

    public function __construct(public readonly Connection $connection, public readonly Clock $clock)
    {
        $this->uow = new DbalUnitOfWork($connection);
        $this->events = new OutboxEventBus($connection, $clock, 'inventory');
        $this->stockRepository = new DbalStockRepository($connection);
        $this->variants = new DbalVariantRefRepository($connection);
        $this->settings = new DbalShopSettingsRepository($connection);
        $this->supplyRepository = new DbalSupplyRepository($connection);
        $this->reservationRepository = new DbalReservationRepository($connection);
        $idempotency = new DbalIdempotencyStore($connection);
        $this->warehouse = new Warehouse($this->stockRepository, $this->variants, $this->settings);
        $this->desk = new ReservationDesk($this->reservationRepository, $this->stockRepository, $this->warehouse, $this->events, $clock);
        $this->stock = new Stock($this->stockRepository, $this->warehouse, $this->events, $clock, $this->uow, $idempotency);
        $this->locations = new Locations($this->stockRepository, $this->warehouse, $this->uow);
        $this->supplies = new Supplies($this->supplyRepository, $this->stockRepository, $this->variants, $this->settings, $this->warehouse, $this->events, $clock, $this->uow, $idempotency);
        $this->reservations = new Reservations($this->desk, $this->reservationRepository, $this->uow);
        $this->transfers = new Transfers($this->stockRepository, new DbalTransferRepository($connection), $this->warehouse, $this->events, $clock, $this->uow);
        $this->counts = new Counts(new DbalCountRepository($connection), $this->stockRepository, $this->variants, $this->warehouse, $this->events, $clock, $this->uow);
        $this->expire = new ExpireReservations($this->reservationRepository, $this->desk, $clock, $this->uow);
    }

    /** @return array<string, callable(array<string, mixed>): void> the event handlers by type (not yet wrapped in a transaction) */
    public function handlers(): array
    {
        $changed = new OnProductChanged($this->variants, $this->stockRepository, $this->events);

        return [
            'account.shop.created.v1' => new OnShopChanged($this->settings, $this->warehouse),
            'catalog.product.created.v1' => $changed,
            'catalog.product.updated.v1' => $changed,
            'catalog.product.archived.v1' => $changed,
            'catalog.product.opening-stock.v1' => new OnOpeningStock($this->stockRepository, $this->warehouse, $this->events, $this->clock),
            'sales.order.placed.v1' => new OnOrderPlaced($this->desk, $this->clock),
            'sales.order.paid.v1' => new OnOrderPaid($this->desk),
            'sales.order.cancelled.v1' => new OnOrderCancelled($this->desk),
            'sales.order.hold-extended.v1' => new OnOrderHoldExtended($this->desk),
            'sales.order.refunded.v1' => new OnOrderRefunded($this->stockRepository, $this->warehouse, $this->events, $this->clock),
        ];
    }
}
