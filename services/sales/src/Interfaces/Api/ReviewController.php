<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Sales\Application\Reviews;
use Gnango\Sales\Domain\Review;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** Reviews: customers write behind their order link, anyone reads the visible ones, the owner hides. */
#[AsController]
final readonly class ReviewController
{
    public function __construct(private GatewayActorResolver $actors, private Reviews $reviews)
    {
    }

    /** `product_id` omitted: a review of the shop itself. */
    #[Route('/api/v1/public/orders/{token}/reviews', methods: ['PUT'])]
    public function write(string $token, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $product = $body['product_id'] ?? null;
        if ($product !== null && (!is_string($product) || !Ids::isValid($product))) {
            throw new InvalidValue('product_id must be a UUID', 'product_id');
        }
        if (!is_int($body['rating'] ?? null)) {
            throw new InvalidValue('rating is a whole number from 1 to 5', 'rating');
        }
        $comment = $body['comment'] ?? null;
        if ($comment !== null && !is_string($comment)) {
            throw new InvalidValue('comment must be text', 'comment');
        }
        $review = $this->reviews->write($token, is_string($product) ? $product : '', $body['rating'], $comment);

        return new JsonResponse($review->toArray());
    }

    #[Route('/api/v1/public/orders/{token}/reviews', methods: ['GET'])]
    public function ofOrder(string $token): JsonResponse
    {
        return new JsonResponse(['items' => array_map(static fn (Review $r): array => $r->toArray(), $this->reviews->ofOrder($token))]);
    }

    #[Route('/api/v1/public/shops/{shopId}/products/{productId}/reviews', methods: ['GET'])]
    public function ofProduct(string $shopId, string $productId, Request $request): JsonResponse
    {
        if (!Ids::isValid($shopId) || !Ids::isValid($productId)) {
            throw new InvalidValue('ids must be UUIDs', 'id');
        }
        $found = $this->reviews->publicOf($shopId, $productId, $request->query->getInt('limit', 20));

        return new JsonResponse(['count' => $found['count'], 'average' => $found['average'], 'items' => array_map(static fn (Review $r): array => $r->toArray(), $found['items'])]);
    }

    #[Route('/api/v1/reviews', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $product = $request->query->getString('product_id');
        if ($product !== '' && !Ids::isValid($product)) {
            throw new InvalidValue('product_id must be a UUID', 'product_id');
        }
        $items = $this->reviews->list($this->actors->resolve($request), $product === '' ? null : $product, $request->query->getInt('limit', 50));

        return new JsonResponse(['items' => array_map(static fn (Review $r): array => $r->toArray(), $items)]);
    }

    #[Route('/api/v1/reviews/{id}', methods: ['PATCH'])]
    public function hide(string $id, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        if (!Ids::isValid($id) || !is_bool($body['hidden'] ?? null)) {
            throw new InvalidValue('id must be a UUID and hidden true or false', 'hidden');
        }

        return new JsonResponse($this->reviews->hide($this->actors->resolve($request), $id, $body['hidden'])->toArray());
    }
}
