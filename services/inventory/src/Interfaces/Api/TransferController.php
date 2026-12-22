<?php

declare(strict_types=1);

namespace Gnango\Inventory\Interfaces\Api;

use Gnango\Inventory\Application\Transfers;
use Gnango\Inventory\Domain\Transfer;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Security\Permission;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/transfers')]
final readonly class TransferController
{
    public function __construct(private GatewayActorResolver $actors, private Transfers $transfers)
    {
    }

    #[Route('', methods: ['POST'])]
    public function move(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $transfer = $this->transfers->move(
            $actor,
            Params::uuid($body['from_location_id'] ?? null, 'from_location_id'),
            Params::uuid($body['to_location_id'] ?? null, 'to_location_id'),
            Params::quantities($body),
            JsonBody::optionalString($body, 'note', 500),
        );

        return new JsonResponse($transfer->toArray($actor->can(Permission::COST_READ)), 201, ['Cache-Control' => 'no-store']);
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request, 20);
        $items = $this->transfers->list($actor, $after, $limit + 1);
        $cost = $actor->can(Permission::COST_READ);
        $body = Params::paged($items, $limit, static fn (Transfer $t): array => $t->toArray($cost), static fn (Transfer $t): string => $t->id);

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), $actor->role->value, ...array_map(static fn (Transfer $t): string => $t->id, $items)]));
    }
}
