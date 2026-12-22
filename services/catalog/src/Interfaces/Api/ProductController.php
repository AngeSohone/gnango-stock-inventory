<?php

declare(strict_types=1);

namespace Gnango\Catalog\Interfaces\Api;

use Gnango\Catalog\Application\CreateProduct;
use Gnango\Catalog\Application\GetProduct;
use Gnango\Catalog\Application\ListProducts;
use Gnango\Catalog\Domain\Product;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/products')]
final readonly class ProductController
{
    public function __construct(
        private GatewayActorResolver $actors,
        private CreateProduct $createProduct,
        private GetProduct $getProduct,
        private ListProducts $listProducts,
    ) {
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $raw = $body['variants'] ?? null;
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new InvalidValue('variants must be a non-empty list', 'variants');
        }
        $variants = [];
        foreach ($raw as $v) {
            if (!is_array($v) || !isset($v['price']) || !is_array($v['price']) || !is_int($v['price']['amount'] ?? null)) {
                throw new InvalidValue('each variant needs a sku and a price {amount, currency}', 'variants');
            }
            $variants[] = [
                'sku' => JsonBody::string($v, 'sku', 40),
                'name' => isset($v['name']) && is_string($v['name']) ? $v['name'] : null,
                'amount' => $v['price']['amount'],
                'currency' => JsonBody::string($v['price'], 'currency', 3),
            ];
        }
        $product = ($this->createProduct)($this->actors->resolve($request), JsonBody::string($body, 'name', 200), $variants);

        return new JsonResponse($product->toArray(), 201, ['Location' => '/api/v1/products/'.$product->id]);
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $items = ($this->listProducts)($this->actors->resolve($request), $request->query->getInt('limit', 50));

        return new JsonResponse(['items' => array_map(static fn (Product $p): array => $p->toArray(), $items)]);
    }

    #[Route('/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(($this->getProduct)($this->actors->resolve($request), $id)->toArray());
    }
}
