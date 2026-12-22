<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\CountSnapshot;
use Gnango\Inventory\Domain\CountStatus;
use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockCount;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Physical counts: start (snapshot of what the system expects), enter what is found, validate (posts the differences). */
final readonly class Counts
{
    public function __construct(
        private CountRepository $counts,
        private StockRepository $stock,
        private VariantRefRepository $variants,
        private Warehouse $warehouse,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** @param ?string $category a category id, `none` (products without one) or null (everything) */
    public function start(Actor $actor, string $locationId, ?string $category = null, string $name = ''): StockCount
    {
        $actor->require(Permission::STOCK_COUNT);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $locationId, $category, $name): StockCount {
            $location = $this->warehouse->location($shop, $locationId);
            $snapshot = array_map(static fn ($i): CountSnapshot => new CountSnapshot($i->variantId, $i->label(), $i->onHand(), $i->avgCost()), $this->stock->atLocation($shop, $location->id, $category));
            if ($snapshot === []) {
                throw new InventoryError('there is no stock to count here', 'NOTHING_TO_COUNT');
            }
            if (count($snapshot) > 10_000) {
                throw new InventoryError('a count holds at most 10,000 lines: count by category', 'COUNT_TOO_LARGE');
            }
            $count = StockCount::start($shop, $location->id, $snapshot, $this->clock->now(), $actor->userId, $name, $category === null || $category === StockRepository::UNCATEGORIZED ? null : $category);
            $this->counts->add($count);

            return $count;
        });
    }

    /** @param array<string, ?int> $counted variant id => counted quantity (null clears) */
    public function enter(Actor $actor, string $id, array $counted, ?int $expectedVersion = null): StockCount
    {
        $actor->require(Permission::STOCK_COUNT);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $counted, $expectedVersion): StockCount {
            $count = $this->counts->get($shop, $id, lock: true) ?? throw new NotFound('count not found');
            $this->checkVersion($count, $expectedVersion);
            $found = [];
            foreach (array_keys($counted) as $variantId) {
                $variantId = (string) $variantId;
                if ($count->line($variantId) !== null) {
                    continue;
                }
                $item = $this->stock->item($shop, $variantId, $count->locationId);
                $ref = $this->variants->find($shop, $variantId);
                if ($item === null && $ref === null) {
                    throw new NotFound("unknown product {$variantId}");
                }
                $found[$variantId] = new CountSnapshot($variantId, $item?->label() ?? $ref->label ?? '', $item?->onHand() ?? 0, $item?->avgCost());
            }
            $count->enter($counted, $found);
            $this->counts->update($count);

            return $count;
        });
    }

    /** Owner: the differences become `count` movements (the stock may go negative: what is on the shelf is the truth). */
    public function validate(Actor $actor, string $id, int $expectedVersion): StockCount
    {
        $actor->require(Permission::STOCK_ADJUST);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $id, $expectedVersion): StockCount {
            $count = $this->counts->get($shop, $id, lock: true) ?? throw new NotFound('count not found');
            $this->checkVersion($count, $expectedVersion);
            $now = $this->clock->now();
            foreach ($count->validate($now, $actor->userId) as $line) {
                $item = $this->warehouse->item($shop, $line->variantId, $count->locationId, $line->label);
                $movement = $item->apply((int) $line->difference(), MovementReason::COUNT, $now, null, true, "count:{$count->id}", $count->name === '' ? null : $count->name, $actor->userId);
                $this->stock->save($item);
                $this->stock->addMovement($movement);
                $this->events->publish($item->pullEvents());
            }
            $this->counts->update($count);
            $this->events->publish($count->pullEvents());

            return $count;
        });
    }

    public function cancel(Actor $actor, string $id): StockCount
    {
        $actor->require(Permission::STOCK_COUNT);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id): StockCount {
            $count = $this->counts->get($shop, $id, lock: true) ?? throw new NotFound('count not found');
            $count->cancel();
            $this->counts->update($count);

            return $count;
        });
    }

    public function get(Actor $actor, string $id): StockCount
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): StockCount => $this->counts->get($shop, $id) ?? throw new NotFound('count not found'));
    }

    /** @return list<StockCount> newest first */
    public function list(Actor $actor, ?CountStatus $status = null, ?string $after = null, int $limit = 50): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => $this->counts->search($shop, $status, $after, Warehouse::page($limit)));
    }

    private function checkVersion(StockCount $count, ?int $expected): void
    {
        if ($expected !== null && $count->version() !== $expected) {
            throw new VersionConflict("resource was modified (current version {$count->version()})");
        }
    }
}
