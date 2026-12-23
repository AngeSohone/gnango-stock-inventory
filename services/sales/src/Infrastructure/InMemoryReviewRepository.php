<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\ReviewRepository;
use Gnango\Sales\Domain\Review;

final class InMemoryReviewRepository implements ReviewRepository
{
    /** @var array<string, Review> */
    private array $reviews = [];

    public function add(Review $review): void
    {
        $this->reviews[$review->id] = $review;
    }

    public function update(Review $review): void
    {
        $this->reviews[$review->id] = $review;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Review
    {
        $r = $this->reviews[$id] ?? null;

        return $r !== null && $r->shopId === $shopId ? $r : null;
    }

    public function find(string $orderId, string $productId, bool $lock = false): ?Review
    {
        foreach ($this->reviews as $r) {
            if ($r->orderId === $orderId && $r->productId === $productId) {
                return $r;
            }
        }

        return null;
    }

    public function list(string $shopId, ?string $productId, bool $visibleOnly, int $limit): array
    {
        $mine = array_values(array_filter($this->reviews, static fn (Review $r): bool => $r->shopId === $shopId
            && ($productId === null || $r->productId === $productId) && (!$visibleOnly || !$r->hidden)));
        usort($mine, static fn (Review $a, Review $b): int => $b->id <=> $a->id);

        return array_slice($mine, 0, $limit);
    }

    public function summary(string $shopId, string $productId): array
    {
        $ratings = array_map(static fn (Review $r): int => $r->rating, $this->list($shopId, $productId, true, PHP_INT_MAX));

        return ['count' => count($ratings), 'average' => $ratings === [] ? null : round(array_sum($ratings) / count($ratings), 1)];
    }

    public function forOrder(string $shopId, string $orderId): array
    {
        return array_values(array_filter($this->reviews, static fn (Review $r): bool => $r->shopId === $shopId && $r->orderId === $orderId));
    }

    public function summaries(string $shopId, array $productIds): array
    {
        $found = [];
        foreach ($productIds as $id) {
            $summary = $this->summary($shopId, $id);
            if ($summary['count'] > 0) {
                $found[$id] = $summary;
            }
        }

        return $found;
    }
}
