<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;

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

    public function byToken(string $token, bool $lock = false): ?Order
    {
        foreach ($this->orders as $order) {
            if (hash_equals($order->token, $token)) {
                return $order;
            }
        }

        return null;
    }

    public function paidBetween(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $mine = array_values(array_filter($this->orders, static fn (Order $o): bool => $o->shopId === $shopId
            && in_array($o->status(), [OrderStatus::PAID, OrderStatus::SHIPPED], true)
            && $o->paidAt() !== null && $o->paidAt() >= $from && $o->paidAt() < $to));
        usort($mine, static fn (Order $a, Order $b): int => [$a->paidAt(), $a->id] <=> [$b->paidAt(), $b->id]);

        return $mine;
    }

    public function createdBetween(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $mine = array_values(array_filter($this->orders, static fn (Order $o): bool => $o->shopId === $shopId && $o->createdAt >= $from && $o->createdAt < $to));
        usort($mine, static fn (Order $a, Order $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        return $mine;
    }

    public function list(string $shopId, ?OrderStatus $status, ?Channel $channel, ?string $customerId, int $limit): array
    {
        $mine = array_values(array_filter($this->orders, static fn (Order $o): bool => $o->shopId === $shopId
            && ($status === null || $o->status() === $status)
            && ($channel === null || $o->channel === $channel)
            && ($customerId === null || $o->customerId === $customerId)));
        usort($mine, static fn (Order $a, Order $b): int => $b->id <=> $a->id);

        return array_slice($mine, 0, $limit);
    }
}
