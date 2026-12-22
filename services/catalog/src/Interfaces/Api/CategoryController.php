<?php

declare(strict_types=1);

namespace Gnango\Catalog\Interfaces\Api;

use Gnango\Catalog\Application\Categories;
use Gnango\Catalog\Domain\Category;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/categories')]
final readonly class CategoryController
{
    public function __construct(private GatewayActorResolver $actors, private Categories $categories)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        return new JsonResponse(['items' => array_map(static fn (Category $c): array => $c->toArray(), $this->categories->list($this->actors->resolve($request)))]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $category = $this->categories->create($this->actors->resolve($request), JsonBody::string($body, 'name', 80), JsonBody::optionalString($body, 'parent_id', 64), JsonBody::optionalString($body, 'product_type', 40));

        return new JsonResponse($category->toArray(), 201, ['ETag' => IfMatch::etag($category->version()), 'Location' => '/api/v1/categories/'.$category->id]);
    }

    #[Route('/{id}', methods: ['PATCH'])]
    public function rename(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $version = IfMatch::version($request);
        $body = JsonBody::read($request);
        $category = $this->categories->rename($actor, $id, $version, JsonBody::string($body, 'name', 80), JsonBody::optionalString($body, 'product_type', 40));

        return new JsonResponse($category->toArray(), 200, ['ETag' => IfMatch::etag($category->version())]);
    }
}
