<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\Review;
use Gnango\Sales\Domain\ShopProfile;

/**
 * Customers' reviews of what they paid for. The customer receives an email (a few days after delivery, or after payment when nothing is
 * shipped) with a link to the order's review page; the token is the proof that they bought. Only a paid order can be reviewed, one
 * review per product and order (they may change it). The owner can hide a review from the public page.
 */
final readonly class Reviews
{
    public const PAGE = 50;

    public function __construct(
        private ReviewRepository $reviews,
        private OrderRepository $orders,
        private ProductRepository $products,
        private ShopRepository $shops,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /**
     * The page the invitation links to: the products of a paid order, with the customer's reviews.
     *
     * @return array{order: Order, shop: ShopProfile, items: list<array{product_id: string, name: string, image: ?string, review: ?Review}>, shop_review: ?Review}
     */
    public function form(string $token): array
    {
        $order = $this->orderByToken($token);
        if ($order->status !== OrderStatus::PAID) {
            throw new NotFound('order not found');
        }

        return $this->unitOfWork->transactional($order->shopId, function () use ($order): array {
            $mine = [];
            foreach ($this->reviews->forOrder($order->shopId, $order->id) as $r) {
                $mine[$r->productId] = $r;
            }
            $items = [];
            foreach (self::productsOf($order) as $productId) {
                $ref = $this->products->get($order->shopId, $productId);
                $label = '';
                foreach ($order->lines as $l) {
                    if ($l->productId === $productId) {
                        $label = $l->label;
                        break;
                    }
                }
                $items[] = ['product_id' => $productId, 'name' => $ref->name ?? $label, 'image' => $ref?->images[0] ?? null, 'review' => $mine[$productId] ?? null];
            }

            return ['order' => $order, 'shop' => $this->shops->get($order->shopId) ?? new ShopProfile($order->shopId), 'items' => $items, 'shop_review' => $mine[$order->shopId] ?? null];
        });
    }

    /** The customer writes (or rewrites) their opinion on one subject of their order; a null `$productId` is a review of the shop itself. */
    public function write(string $token, ?string $productId, int $rating, ?string $comment): Review
    {
        $order = $this->orderByToken($token);
        $productId ??= $order->shopId;

        return $this->unitOfWork->transactional($order->shopId, function () use ($order, $productId, $rating, $comment): Review {
            $review = $this->reviews->find($order->id, $productId, lock: true);
            if ($review === null) {
                $review = Review::write($order, $productId, $rating, $comment, $this->clock->now());
                $this->reviews->add($review);
            } else {
                $review->edit($rating, $comment);
                $this->reviews->update($review);
            }

            return $review;
        });
    }

    /**
     * Public: what customers say about a product (hidden reviews left out).
     *
     * @return array{summary: array{count: int, average: float|null}, reviews: list<Review>}
     */
    public function ofProduct(string $shopId, string $productId): array
    {
        return $this->unitOfWork->transactional($shopId, fn (): array => [
            'summary' => $this->reviews->summary($shopId, $productId),
            'reviews' => $this->reviews->list($shopId, $productId, true, self::PAGE),
        ]);
    }

    /**
     * Back office: the shop's latest reviews, hidden ones included, with the product's name.
     *
     * @return list<array{0: Review, 1: string}>
     */
    public function recent(Actor $actor, ?string $productId): array
    {
        $actor->require(Permission::SALES_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $productId): array {
            $out = [];
            foreach ($this->reviews->list($shopId, $productId, false, self::PAGE) as $r) {
                $out[] = [$r, $r->isShopReview() ? '' : ($this->products->get($shopId, $r->productId)->name ?? '—')];
            }

            return $out;
        });
    }

    public function hide(Actor $actor, string $id, bool $hidden): Review
    {
        $actor->require(Permission::ORDERS_MANAGE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $id, $hidden): Review {
            $review = $this->reviews->get($shopId, $id, lock: true) ?? throw new NotFound('review not found');
            $review->hidden = $hidden;
            $this->reviews->update($review);

            return $review;
        });
    }

    /** @return list<string> */
    public static function productsOf(Order $order): array
    {
        $seen = [];
        foreach ($order->lines as $line) {
            if ($line->productId !== null && !in_array($line->productId, $seen, true)) {
                $seen[] = $line->productId;
            }
        }

        return $seen;
    }

    private function orderByToken(string $token): Order
    {
        $order = $this->unitOfWork->system(fn (): ?Order => strlen($token) >= 10 && strlen($token) <= 64 ? $this->orders->byToken($token) : null);

        return $order ?? throw new NotFound('order not found');
    }
}
