<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Review;

/** What customers who paid say about a product or the shop. The order link is the proof; the owner can hide a review. */
final readonly class Reviews
{
    public function __construct(private ReviewRepository $reviews, private OrderRepository $orders, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    /** The customer writes (or rewrites) their opinion on one subject of their order; an empty `$productId` is a review of the shop itself. */
    public function write(string $token, string $productId, int $rating, ?string $comment): Review
    {
        return $this->unitOfWork->system(function () use ($token, $productId, $rating, $comment): Review {
            $order = $this->orders->byToken($token) ?? throw new NotFound('order not found');
            $productId = $productId === '' ? $order->shopId : $productId;
            $existing = $this->reviews->find($order->id, $productId, lock: true);
            if ($existing !== null) {
                $existing->edit($rating, $comment);
                $this->reviews->update($existing);

                return $existing;
            }
            $review = Review::write($order, $productId, $rating, $comment, $this->clock->now());
            $this->reviews->add($review);

            return $review;
        });
    }

    /**
     * What the customer already said about the subjects of their order.
     *
     * @return list<Review>
     */
    public function ofOrder(string $token): array
    {
        return $this->unitOfWork->system(function () use ($token): array {
            $order = $this->orders->byToken($token) ?? throw new NotFound('order not found');
            $found = [];
            foreach ([$order->shopId, ...array_map(static fn ($l): ?string => $l->productId, $order->lines)] as $subject) {
                if ($subject !== null && ($review = $this->reviews->find($order->id, $subject)) !== null) {
                    $found[$review->id] = $review;
                }
            }

            return array_values($found);
        });
    }

    /**
     * Public: the visible reviews of a product, and their summary.
     *
     * @return array{count: int, average: float|null, items: list<Review>}
     */
    public function publicOf(string $shopId, string $productId, int $limit = 20): array
    {
        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $productId, $limit): array {
            $items = $this->reviews->list($shopId, $productId, true, max(1, min($limit, 100)));

            return $this->reviews->summary($shopId, $productId) + ['items' => $items];
        });
    }

    /** @return list<Review> */
    public function list(Actor $actor, ?string $productId, int $limit = 50): array
    {
        $actor->require(Permission::SALES_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => $this->reviews->list($shop, $productId, false, max(1, min($limit, 200))));
    }

    public function hide(Actor $actor, string $id, bool $hidden): Review
    {
        $actor->require(Permission::SALES_MANAGE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $hidden): Review {
            $review = $this->reviews->get($shop, $id, lock: true) ?? throw new NotFound('review not found');
            $review->hidden = $hidden;
            $this->reviews->update($review);

            return $review;
        });
    }
}
