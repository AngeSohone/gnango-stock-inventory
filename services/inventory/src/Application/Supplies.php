<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\InsufficientStock;
use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\Supply;
use Gnango\Inventory\Domain\SupplyLineSpec;
use Gnango\Inventory\Domain\SupplyStatus;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Orders to providers: draft, order, receive into stock at the landed cost, send goods back, and what was spent. */
final readonly class Supplies
{
    public function __construct(
        private SupplyRepository $supplies,
        private StockRepository $stock,
        private VariantRefRepository $variants,
        private ShopSettingsRepository $settings,
        private Warehouse $warehouse,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
        private IdempotencyStore $idempotency,
    ) {
    }

    /** @param list<SupplyLineSpec> $lines */
    public function create(Actor $actor, Currency $currency, array $lines, ?string $providerId = null, ?Money $fees = null, ?Money $discount = null, ?string $reference = null, ?string $notes = null): Supply
    {
        $actor->require(Permission::SUPPLY_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $currency, $lines, $providerId, $fees, $discount, $reference, $notes): Supply {
            $settings = $this->settings->get($shop);
            if ($settings !== null && $settings->currency !== $currency) {
                throw new InventoryError("supplies are recorded in the shop currency {$settings->currency->value}", 'SUPPLY_CURRENCY_MUST_BE_SHOP_CURRENCY', 'currency');
            }
            $supply = Supply::create($shop, $currency, $this->labelled($shop, $lines), $providerId, $fees, $discount, $reference, $notes);
            $this->supplies->add($supply);
            $this->events->publish($supply->pullEvents());

            return $supply;
        });
    }

    /** @param ?list<SupplyLineSpec> $lines */
    public function update(Actor $actor, string $id, int $expectedVersion, ?array $lines = null, ?Money $fees = null, ?Money $discount = null, ?string $providerId = null, ?string $reference = null, ?string $notes = null): Supply
    {
        return $this->change($actor, $id, $expectedVersion, fn (Supply $s) => $s->update($lines === null ? null : $this->labelled($actor->shop(), $lines), $fees, $discount, $providerId, $reference, $notes));
    }

    public function order(Actor $actor, string $id, int $expectedVersion): Supply
    {
        return $this->change($actor, $id, $expectedVersion, static fn (Supply $s) => $s->markOrdered());
    }

    public function cancel(Actor $actor, string $id, int $expectedVersion): Supply
    {
        return $this->change($actor, $id, $expectedVersion, static fn (Supply $s) => $s->cancel());
    }

    /**
     * Receive goods: stock goes up at the landed cost and the weighted-average cost is updated. Under an `Idempotency-Key`.
     *
     * @param ?array<string, int> $quantities line id => quantity (null: everything remaining)
     *
     * @return array{body: array<string, mixed>, replayed: bool}
     */
    public function receive(Actor $actor, string $id, string $key, ?string $locationId = null, ?array $quantities = null, ?int $expectedVersion = null): array
    {
        $actor->require(Permission::SUPPLY_RECEIVE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $id, $key, $locationId, $quantities, $expectedVersion): array {
            $scope = "inventory.receive:{$id}";
            $stored = $this->idempotency->find($shop, $scope, $key);
            if ($stored !== null) {
                return ['body' => $stored, 'replayed' => true];
            }
            $now = $this->clock->now();
            $supply = $this->supplies->get($shop, $id, lock: true) ?? throw new NotFound('supply not found');
            $this->checkVersion($supply, $expectedVersion);
            $location = $this->warehouse->location($shop, $locationId ?? $supply->locationId());
            $receptions = $supply->receive($location->id, $now, $quantities);
            $items = [];
            foreach ($receptions as $reception) {
                $item = $this->warehouse->item($shop, $reception->line->variantId, $location->id, $reception->line->label);
                $movement = $item->apply($reception->quantity, MovementReason::SUPPLY, $now, $reception->landedUnitCost, false, "supply:{$supply->id}", null, $actor->userId, $supply->providerId());
                $this->stock->save($item);
                $this->stock->addMovement($movement);
                $this->events->publish($item->pullEvents());
                $items[] = $item;
            }
            $this->supplies->update($supply);
            $this->events->publish($supply->pullEvents());
            $cost = $actor->can(Permission::COST_READ);
            $body = ['supply' => $supply->toArray(), 'stock' => array_map(static fn (StockItem $i): array => $i->toArray($cost), $items)];
            $this->idempotency->remember($shop, $scope, $key, $body, $now);

            return ['body' => $body, 'replayed' => false];
        });
    }

    /**
     * Owner: received goods go back to the provider (damaged, wrong item). Stock leaves the supply's location; the average
     * cost does not change.
     *
     * @param array<string, int> $quantities line id => quantity
     */
    public function returnToProvider(Actor $actor, string $id, array $quantities, ?string $reason, int $expectedVersion): Supply
    {
        $actor->require(Permission::STOCK_ADJUST);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $id, $quantities, $reason, $expectedVersion): Supply {
            $supply = $this->supplies->get($shop, $id, lock: true) ?? throw new NotFound('supply not found');
            $this->checkVersion($supply, $expectedVersion);
            $locationId = $supply->locationId() ?? throw new InventoryError('this supply was never received', 'NOT_RECEIVED');
            $now = $this->clock->now();
            foreach ($supply->returnToProvider($quantities, $reason) as [$line, $quantity]) {
                $item = $this->stock->item($shop, $line->variantId, $locationId, lock: true);
                if ($item === null || $quantity > $item->available()) {
                    $available = $item?->available() ?? 0;
                    throw new InsufficientStock($available, $quantity, "only {$available} of '{$line->label}' left to return");
                }
                $note = mb_substr(trim((string) $reason), 0, 500);
                $movement = $item->apply(-$quantity, MovementReason::RETURN, $now, null, false, "supply:{$supply->id}", $note === '' ? null : $note, $actor->userId, $supply->providerId());
                $this->stock->save($item);
                $this->stock->addMovement($movement);
                $this->events->publish($item->pullEvents());
            }
            $this->supplies->update($supply);
            $this->events->publish($supply->pullEvents());

            return $supply;
        });
    }

    public function get(Actor $actor, string $id): Supply
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): Supply => $this->supplies->get($shop, $id) ?? throw new NotFound('supply not found'));
    }

    /** @return list<Supply> newest first */
    public function list(Actor $actor, ?SupplyStatus $status = null, ?string $providerId = null, ?string $after = null, int $limit = 50): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => $this->supplies->search($shop, $status, $providerId, $after, Warehouse::page($limit)));
    }

    /**
     * What the shop spent on supplies each month (by the day they were received): the cost side of the monthly analysis.
     *
     * @return list<array{month: string, supplies: int, total: Money}>
     */
    public function monthlySpending(Actor $actor, int $months): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();
        $first = $this->clock->now()->modify('first day of this month')->setTime(0, 0);
        $start = $first->modify('-'.($months - 1).' months');
        $end = $first->modify('first day of next month');
        $received = $this->unitOfWork->transactional($shop, fn (): array => $this->supplies->receivedBetween($shop, $start, $end));
        $byMonth = [];
        foreach ($received as $supply) {
            $at = $supply->receivedAt() ?? throw new \LogicException('a received supply has a date');
            $key = $at->format('Y-m').'|'.$supply->currency->value;
            $byMonth[$key] ??= ['month' => $at->format('Y-m'), 'supplies' => 0, 'amount' => 0, 'currency' => $supply->currency];
            ++$byMonth[$key]['supplies'];
            $byMonth[$key]['amount'] += $supply->total();
        }
        ksort($byMonth);

        return array_values(array_map(static fn (array $m): array => ['month' => $m['month'], 'supplies' => $m['supplies'], 'total' => new Money($m['amount'], $m['currency'])], $byMonth));
    }

    /** @param callable(Supply): mixed $apply */
    private function change(Actor $actor, string $id, int $expectedVersion, callable $apply): Supply
    {
        $actor->require(Permission::SUPPLY_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $expectedVersion, $apply): Supply {
            $supply = $this->supplies->get($shop, $id, lock: true) ?? throw new NotFound('supply not found');
            $this->checkVersion($supply, $expectedVersion);
            $apply($supply);
            $this->supplies->update($supply);
            $this->events->publish($supply->pullEvents());

            return $supply;
        });
    }

    private function checkVersion(Supply $supply, ?int $expected): void
    {
        if ($expected !== null && $supply->version() !== $expected) {
            throw new VersionConflict("resource was modified (current version {$supply->version()})");
        }
    }

    /**
     * @param list<SupplyLineSpec> $specs
     *
     * @return list<SupplyLineSpec>
     */
    private function labelled(string $shop, array $specs): array
    {
        $labelled = [];
        foreach ($specs as $spec) {
            $ref = $this->variants->find($shop, $spec->variantId);
            if ($ref !== null && !$ref->active) {
                throw new InventoryError("'{$ref->label}' is archived", 'VARIANT_ARCHIVED', 'lines');
            }
            $labelled[] = new SupplyLineSpec($spec->variantId, $spec->quantity, $spec->unitCost, $spec->label !== '' ? $spec->label : ($ref->label ?? ''));
        }

        return $labelled;
    }
}
