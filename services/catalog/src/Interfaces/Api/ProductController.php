<?php

declare(strict_types=1);

namespace Gnango\Catalog\Interfaces\Api;

use Gnango\Catalog\Application\Products;
use Gnango\Catalog\Domain\Product;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\Cursor;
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
#[Route('/api/v1/products')]
final readonly class ProductController
{
    public function __construct(private GatewayActorResolver $actors, private Products $products)
    {
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $product = $this->products->create(
            $actor,
            JsonBody::string($body, 'name', 160),
            CatalogRequest::variants($body),
            CatalogRequest::details($body),
            !array_key_exists('published', $body) || (bool) $body['published'],
        );

        return $this->reply($actor, $product, 201, ['Location' => '/api/v1/products/'.$product->id]);
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $limit = max(1, min($request->query->getInt('limit', 50), Products::MAX_PAGE));
        $active = $request->query->has('active') ? $request->query->getBoolean('active') : true;
        $items = $this->products->list(
            $actor,
            $this->text($request, 'q'),
            $this->text($request, 'category_id'),
            $this->text($request, 'provider_id'),
            $active,
            Cursor::decode($this->text($request, 'cursor')),
            $limit + 1,
        );
        $more = count($items) > $limit;
        $items = array_slice($items, 0, $limit);
        $last = end($items);
        $cost = $actor->can(Permission::COST_READ);

        return new JsonResponse([
            'items' => array_map(static fn (Product $p): array => $p->toArray($cost), $items),
            'next_cursor' => $more && $last !== false && $this->text($request, 'q') === null ? Cursor::encode($last->id) : null,
        ]);
    }

    #[Route('/lookup', methods: ['GET'])]
    public function lookup(Request $request): Response
    {
        $actor = $this->actors->resolve($request);

        return $this->reply($actor, $this->products->lookup($actor, $this->text($request, 'code') ?? throw new InvalidValue('code is required', 'code')));
    }

    #[Route('/discounts', methods: ['PUT'])]
    public function discounts(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $ids = JsonBody::optionalStrings($body, 'product_ids');
        $discount = $body['discount'] ?? null;
        if ($discount !== null && !is_array($discount)) {
            throw new InvalidValue('discount is an object, or null to end the sale', 'discount');
        }

        return new JsonResponse(['updated' => $this->products->setDiscounts($actor, $ids, JsonBody::optionalString($body, 'category_id', 64), JsonBody::flag($body, 'all'), $discount)]);
    }

    /** Operations: announce every category and product again so a rebuilt consumer catches up. */
    #[Route('/republish', methods: ['POST'])]
    public function republish(Request $request): JsonResponse
    {
        return new JsonResponse(['republished' => $this->products->republish($this->actors->resolve($request))], 202);
    }

    #[Route('/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);

        return $this->reply($actor, $this->products->get($actor, $id), request: $request);
    }

    #[Route('/{id}', methods: ['PATCH'])]
    public function update(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $version = IfMatch::version($request);

        return $this->reply($actor, $this->products->update($actor, $id, $version, CatalogRequest::details(JsonBody::read($request), true)));
    }

    #[Route('/{id}', methods: ['DELETE'])]
    public function archive(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);

        return $this->reply($actor, $this->products->archive($actor, $id, IfMatch::version($request)));
    }

    #[Route('/{id}/variants', methods: ['POST'])]
    public function addVariant(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $version = IfMatch::version($request);

        return $this->reply($actor, $this->products->addVariant($actor, $id, $version, CatalogRequest::variant(JsonBody::read($request))), 201);
    }

    #[Route('/{id}/variants/{variantId}', methods: ['PUT'])]
    public function updateVariant(string $id, string $variantId, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $version = IfMatch::version($request);

        return $this->reply($actor, $this->products->updateVariant($actor, $id, $variantId, $version, CatalogRequest::variant(JsonBody::read($request))));
    }

    /** @param array<string, string> $headers */
    private function reply(Actor $actor, Product $product, int $status = 200, array $headers = [], ?Request $request = null): Response
    {
        $etag = Conditional::strong($product->version());
        $body = $product->toArray($actor->can(Permission::COST_READ));
        if ($request !== null) {
            return Conditional::json($request, $body, $etag, Conditional::REVALIDATE, $status, $headers);
        }

        return new JsonResponse($body, $status, $headers + ['ETag' => $etag]);
    }

    private function text(Request $request, string $key): ?string
    {
        $value = $request->query->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
