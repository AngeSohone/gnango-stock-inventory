<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\CreateShop;
use Gnango\Account\Application\GetShop;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/shops')]
final readonly class ShopController
{
    public function __construct(
        private GatewayActorResolver $actors,
        private CreateShop $createShop,
        private GetShop $getShop,
    ) {
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $shop = ($this->createShop)(
            $this->actors->resolve($request),
            JsonBody::string($body, 'name', 120),
            JsonBody::string($body, 'currency', 3),
        );

        return new JsonResponse($shop->toArray(), 201, ['Location' => '/api/v1/shops/'.$shop->id]);
    }

    #[Route('/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(($this->getShop)($this->actors->resolve($request), $id)->toArray());
    }
}
