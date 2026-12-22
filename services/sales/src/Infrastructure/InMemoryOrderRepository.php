<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Domain\Order;

final class InMemoryOrderRepository implements OrderRepository
{
    /** @var array<string, Order> */
    private array $orders = [];

    public function add(Order $order): void
    {
        $this->orders[$order->id] = $order;
    }

    public function update(Order $order): void
    {
        $this->orders[$order->id] = $order;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Order
    {
        $order = $this->orders[$id] ?? null;

        return $order !== null && $order->shopId === $shopId ? $order : null;
    }

    public function list(string $shopId, int $limit): array
    {
        $mine = array_values(array_filter($this->orders, static fn (Order $o): bool => $o->shopId === $shopId));
        usort($mine, static fn (Order $a, Order $b): int => $b->id <=> $a->id);

        return array_slice($mine, 0, $limit);
    }
}
