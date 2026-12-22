<?php

declare(strict_types=1);

namespace Gnango\Inventory\Interfaces\Api;

use Gnango\Inventory\Application\Locations;
use Gnango\Inventory\Domain\Location;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/locations')]
final readonly class LocationController
{
    public function __construct(private GatewayActorResolver $actors, private Locations $locations)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $locations = $this->locations->list($actor);
        $etag = Conditional::weak([$actor->shop(), ...array_map(static fn (Location $l): string => $l->id.':'.$l->name, $locations)]);

        return Conditional::json($request, array_map(static fn (Location $l): array => $l->toArray(), $locations), $etag);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $location = $this->locations->create($this->actors->resolve($request), JsonBody::string(JsonBody::read($request), 'name', 80));

        return new JsonResponse($location->toArray(), 201, ['Location' => '/api/v1/locations/'.$location->id]);
    }
}
