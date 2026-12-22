<?php

declare(strict_types=1);

namespace Gnango\Inventory\Interfaces\Api;

use Gnango\Inventory\Application\RepublishStock;
use Gnango\Inventory\Application\Stock;
use Gnango\Inventory\Application\StockRepository;
use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\StockMovement;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/stock')]
final readonly class StockController
{
    private const UUID = '[0-9a-fA-F-]{36}';

    public function __construct(private GatewayActorResolver $actors, private Stock $stock, private RepublishStock $republish)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request);
        $category = $request->query->get('category_id');
        $items = $this->stock->list(
            $actor,
            Params::queryUuid($request, 'location_id'),
            $request->query->getBoolean('low_only'),
            null,
            $after,
            $limit + 1,
            $category === StockRepository::UNCATEGORIZED ? $category : Params::optionalUuid(is_string($category) ? $category : null, 'category_id'),
        );
        $body = Params::paged($items, $limit, fn (StockItem $i): array => $i->toArray($this->costs($actor)), static fn (StockItem $i): string => $i->id);

        return Conditional::json($request, $body, $this->etag($actor, $items));
    }

    #[Route('/by-category', methods: ['GET'])]
    public function byCategory(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $rows = array_map(fn ($c): array => $c->toArray($this->costs($actor)), $this->stock->byCategory($actor, Params::queryUuid($request, 'location_id'), $request->query->getBoolean('low_only')));

        return Conditional::json($request, $rows, Conditional::weak([$actor->shop(), $actor->role->value, json_encode($rows, \JSON_THROW_ON_ERROR)]));
    }

    #[Route('/availability', methods: ['GET'])]
    public function availability(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $raw = Params::queryList($request, 'variant_id');
        if ($raw === [] || count($raw) > 200) {
            throw new InvalidValue('send 1 to 200 variant_id values', 'variant_id');
        }
        $ids = array_values(array_unique(array_map(static fn (mixed $v): string => Params::uuid($v, 'variant_id'), $raw)));
        $items = $this->stock->list($actor, null, false, $ids, null, 201);
        $out = [];
        foreach ($ids as $id) {
            $mine = array_values(array_filter($items, static fn (StockItem $i): bool => $i->variantId === $id));
            $out[] = $this->availabilityOf($actor, $id, $mine);
        }

        return Conditional::json($request, $out, $this->etag($actor, $items));
    }

    #[Route('/movements', methods: ['GET'])]
    public function movements(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request);
        $moves = $this->stock->movements($actor, Params::queryUuid($request, 'variant_id'), $after, $limit + 1);
        $body = Params::paged($moves, $limit, fn (StockMovement $m): array => $m->toArray($this->costs($actor)), static fn (StockMovement $m): string => $m->id);

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), $actor->role->value, ...array_map(static fn (StockMovement $m): string => $m->id, $moves)]), Conditional::REVALIDATE);
    }

    #[Route('/valuation', methods: ['GET'])]
    public function valuation(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $v = $this->stock->valuation($actor);
        $showCost = $this->costs($actor);
        $body = [
            'units' => $v['units'],
            'reserved' => $v['reserved'],
            'lines' => $v['lines'],
            'value' => $showCost ? $v['value']?->toArray() : null,
            'by_location' => array_map(static fn ($l): array => $l->toArray($showCost), $v['by_location']),
            'by_category' => array_map(static fn ($c): array => $c->toArray($showCost), $v['by_category']),
        ];

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), $actor->role->value, json_encode($body, \JSON_THROW_ON_ERROR)]));
    }

    #[Route('/republish', methods: ['POST'])]
    public function republish(Request $request): JsonResponse
    {
        return new JsonResponse(['republished' => ($this->republish)($this->actors->resolve($request))]);
    }

    #[Route('/adjustments', methods: ['POST'])]
    public function adjust(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $actor->require(Permission::STOCK_ADJUST);
        $key = Params::idempotencyKey($request);
        $body = JsonBody::read($request);
        $quantity = $body['quantity'] ?? null;
        if (!is_int($quantity)) {
            throw new InvalidValue('quantity must be a whole number', 'quantity');
        }
        $reason = MovementReason::tryFrom(JsonBody::string($body, 'reason', 20)) ?? throw new InventoryError('unknown reason', 'INVALID_REASON', 'reason');
        $cost = null;
        if (is_array($body['unit_cost'] ?? null)) {
            $cost = Money::of(is_int($body['unit_cost']['amount'] ?? null) ? $body['unit_cost']['amount'] : throw new InvalidValue('unit_cost.amount must be a whole amount', 'unit_cost'), (string) ($body['unit_cost']['currency'] ?? ''));
        }
        $result = $this->stock->adjust($actor, Params::uuid($body['variant_id'] ?? null, 'variant_id'), $quantity, $reason, Params::optionalUuid($body['location_id'] ?? null, 'location_id'), JsonBody::optionalString($body, 'note', 500), $cost, $key);

        return new JsonResponse($result['body'], 201, ['Cache-Control' => 'no-store'] + ($result['replayed'] ? ['Idempotent-Replayed' => 'true'] : []));
    }

    #[Route('/{variantId}/provenance', requirements: ['variantId' => self::UUID], methods: ['GET'])]
    public function provenance(string $variantId, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $rows = array_map(fn ($p): array => $p->toArray($this->costs($actor)), $this->stock->provenance($actor, $variantId));

        return Conditional::json($request, $rows, Conditional::weak([$actor->shop(), $actor->role->value, json_encode($rows, \JSON_THROW_ON_ERROR)]));
    }

    /** The movements of one variant: kept from the first PHP version. */
    #[Route('/{variantId}/movements', requirements: ['variantId' => self::UUID], methods: ['GET'])]
    public function variantMovements(string $variantId, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request);
        $moves = $this->stock->movements($actor, $variantId, $after, $limit + 1);

        return new JsonResponse(Params::paged($moves, $limit, fn (StockMovement $m): array => $m->toArray($this->costs($actor)), static fn (StockMovement $m): string => $m->id));
    }

    #[Route('/{variantId}', requirements: ['variantId' => self::UUID], methods: ['GET'])]
    public function variant(string $variantId, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $items = $this->stock->ofVariant($actor, $variantId);

        return Conditional::json($request, $this->availabilityOf($actor, $variantId, $items), $this->etag($actor, $items));
    }

    /**
     * @param list<StockItem> $items
     *
     * @return array<string, mixed>
     */
    private function availabilityOf(Actor $actor, string $variantId, array $items): array
    {
        return [
            'variant_id' => $variantId,
            'on_hand' => array_sum(array_map(static fn (StockItem $i): int => $i->onHand(), $items)),
            'available' => array_sum(array_map(static fn (StockItem $i): int => $i->available(), $items)),
            'locations' => array_map(fn (StockItem $i): array => $i->toArray($this->costs($actor)), $items),
        ];
    }

    /** @param list<StockItem> $items */
    private function etag(Actor $actor, array $items): string
    {
        return Conditional::weak([$actor->shop(), $actor->role->value, ...array_map(static fn (StockItem $i): string => $i->id.':'.$i->version(), $items)]);
    }

    private function costs(Actor $actor): bool
    {
        return $actor->can(Permission::COST_READ);
    }
}
