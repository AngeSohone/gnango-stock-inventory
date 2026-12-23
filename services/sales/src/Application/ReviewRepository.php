<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Review;

interface ReviewRepository
{
    public function add(Review $review): void;

    public function update(Review $review): void;

    public function get(string $shopId, string $id, bool $lock = false): ?Review;

    public function find(string $orderId, string $productId, bool $lock = false): ?Review;

    /** @return list<Review> newest first; a product id of null means every subject of the shop */
    public function list(string $shopId, ?string $productId, bool $visibleOnly, int $limit): array;

    /** @return array{count: int, average: float|null} the visible reviews of a product (or of the shop, with its id) */
    public function summary(string $shopId, string $productId): array;

    /** @return list<Review> every review of an order */
    public function forOrder(string $shopId, string $orderId): array;

    /**
     * @param list<string> $productIds
     *
     * @return array<string, array{count: int, average: float|null}> the visible reviews, by product (a product without review is absent)
     */
    public function summaries(string $shopId, array $productIds): array;
}
