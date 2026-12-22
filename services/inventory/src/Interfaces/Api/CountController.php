<?php

declare(strict_types=1);

namespace Gnango\Inventory\Interfaces\Api;

use Gnango\Inventory\Application\Counts;
use Gnango\Inventory\Application\StockRepository;
use Gnango\Inventory\Domain\CountStatus;
use Gnango\Inventory\Domain\StockCount;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/stock-counts')]
final readonly class CountController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];

    public function __construct(private GatewayActorResolver $actors, private Counts $counts)
    {
    }

    #[Route('', methods: ['POST'])]
    public function start(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $category = $body['category_id'] ?? null;
        $category = $category === StockRepository::UNCATEGORIZED ? $category : Params::optionalUuid($category, 'category_id');
        $count = $this->counts->start($actor, Params::uuid($body['location_id'] ?? null, 'location_id'), $category, JsonBody::optionalString($body, 'name', 80) ?? '');

        return $this->one($actor, $count, 201);
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request);
        $status = $request->query->get('status');
        $enum = is_string($status) && $status !== '' ? (CountStatus::tryFrom($status) ?? throw new InvalidValue('unknown status', 'status')) : null;
        $items = $this->counts->list($actor, $enum, $after, $limit + 1);
        $cost = $actor->can(Permission::COST_READ);
        $body = Params::paged($items, $limit, static fn (StockCount $c): array => $c->toArray(false, $cost), static fn (StockCount $c): string => $c->id);

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), $actor->role->value, ...array_map(static fn (StockCount $c): string => $c->id.':'.$c->version(), $items)]));
    }

    #[Route('/{id}', requirements: self::ID, methods: ['GET'])]
    public function get(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $count = $this->counts->get($actor, $id);

        return Conditional::json($request, $count->toArray(true, $actor->can(Permission::COST_READ)), Conditional::weak([$actor->role->value, $count->id.':'.$count->version()]), Conditional::NO_STORE);
    }

    #[Route('/{id}/lines', requirements: self::ID, methods: ['PUT'])]
    public function enter(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $lines = $body['lines'] ?? null;
        if (!is_array($lines) || $lines === [] || count($lines) > 1000) {
            throw new InvalidValue('send 1 to 1000 lines', 'lines');
        }
        $counted = [];
        foreach ($lines as $line) {
            if (!is_array($line) || (array_key_exists('counted', $line) && $line['counted'] !== null && !is_int($line['counted']))) {
                throw new InvalidValue('each line needs a variant_id and counted (a whole number or null)', 'lines');
            }
            $counted[Params::uuid($line['variant_id'] ?? null, 'variant_id')] = $line['counted'] ?? null;
        }

        return $this->one($actor, $this->counts->enter($actor, $id, $counted, Params::optionalVersion($request)));
    }

    #[Route('/{id}/validate', requirements: self::ID, methods: ['POST'])]
    public function validate(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);

        return $this->one($actor, $this->counts->validate($actor, $id, IfMatch::version($request)));
    }

    #[Route('/{id}/cancel', requirements: self::ID, methods: ['POST'])]
    public function cancel(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);

        return $this->one($actor, $this->counts->cancel($actor, $id));
    }

    private function one(Actor $actor, StockCount $count, int $status = 200): JsonResponse
    {
        return new JsonResponse($count->toArray(true, $actor->can(Permission::COST_READ)), $status, ['ETag' => IfMatch::etag($count->version()), 'Cache-Control' => 'no-store']);
    }
}
