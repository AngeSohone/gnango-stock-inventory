<?php

declare(strict_types=1);

namespace Gnango\Inventory\Interfaces\Api;

use Gnango\Inventory\Application\AdjustStock;
use Gnango\Inventory\Application\ListMovements;
use Gnango\Inventory\Application\ListStock;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\StockMovement;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/stock')]
final readonly class StockController
{
    public function __construct(
        private GatewayActorResolver $actors,
        private AdjustStock $adjustStock,
        private ListStock $listStock,
        private ListMovements $listMovements,
    ) {
    }

    #[Route('/adjustments', methods: ['POST'])]
    public function adjust(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $quantity = $body['quantity'] ?? null;
        if (!is_int($quantity)) {
            throw new InvalidValue('quantity must be a whole number', 'quantity');
        }
        $location = isset($body['location_id']) ? $this->uuid($body, 'location_id') : null;
        $note = isset($body['note']) && is_string($body['note']) && trim($body['note']) !== '' ? mb_substr(trim($body['note']), 0, 500) : null;
        $result = ($this->adjustStock)(
            $this->actors->resolve($request),
            $this->uuid($body, 'variant_id'),
            $quantity,
            MovementReason::manual(JsonBody::string($body, 'reason', 20)),
            $location,
            $note,
        );

        return new JsonResponse(['item' => $result['item']->toArray(), 'movement' => $result['movement']->toArray()], 201);
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $items = ($this->listStock)($this->actors->resolve($request), $request->query->getInt('limit', 50));

        return new JsonResponse(['items' => array_map(static fn (StockItem $i): array => $i->toArray(), $items)]);
    }

    #[Route('/{variantId}/movements', methods: ['GET'])]
    public function movements(string $variantId, Request $request): JsonResponse
    {
        if (!Ids::isValid($variantId)) {
            throw new InvalidValue('variantId must be a UUID', 'variant_id');
        }
        $moves = ($this->listMovements)($this->actors->resolve($request), $variantId, $request->query->getInt('limit', 50));

        return new JsonResponse(['items' => array_map(static fn (StockMovement $m): array => $m->toArray(), $moves)]);
    }

    /** @param array<string, mixed> $body */
    private function uuid(array $body, string $key): string
    {
        $value = JsonBody::string($body, $key, 36);
        if (!Ids::isValid($value)) {
            throw new InvalidValue("{$key} must be a UUID", $key);
        }

        return $value;
    }
}
