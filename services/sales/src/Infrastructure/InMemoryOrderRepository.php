<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;

final class InMemoryOrderRepository implements OrderRepository
{
    /** @var array<string, Order> */
    private array $orders = [];
    /** @var array<string, int> the version stored, by id */
    private array $stored = [];

    public function add(Order $order): void
    {
        foreach ($this->orders as $o) {
            if ($o->shopId === $order->shopId && $o->number === $order->number) {
                throw new AlreadyExists('this order number was just taken, retry');
            }
        }
        $this->orders[$order->id] = $order;
        $this->stored[$order->id] = $order->version;
    }

    public function save(Order $order): void
    {
        if (($this->stored[$order->id] ?? null) !== $order->version) {
            throw new VersionConflict('the order was modified by someone else');
        }
        $this->orders[$order->id] = $order;
        $this->stored[$order->id] = ++$order->version;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Order
    {
        $o = $this->orders[$id] ?? null;

        return $o !== null && $o->shopId === $shopId ? $o : null;
    }

    public function byToken(string $token): ?Order
    {
        foreach ($this->orders as $o) {
            if ($token !== '' && $o->token === $token) {
                return $o;
            }
        }

        return null;
    }

    public function byCourierToken(string $token): ?Order
    {
        foreach ($this->orders as $o) {
            if ($token !== '' && $o->courierToken === $token) {
                return $o;
            }
        }

        return null;
    }

    public function search(string $shopId, ?OrderStatus $status, ?Channel $channel, ?string $customerId, ?string $after, int $limit): array
    {
        $found = array_values(array_filter($this->orders, static fn (Order $o): bool => $o->shopId === $shopId
            && ($status === null || $o->status === $status)
            && ($channel === null || $o->channel === $channel)
            && ($customerId === null || $o->buyer->customerId === $customerId)
            && ($after === null || $o->id < $after)));
        usort($found, static fn (Order $a, Order $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, $limit);
    }

    public function overdue(\DateTimeImmutable $now, int $limit): array
    {
        $found = array_values(array_filter($this->orders, static fn (Order $o): bool => $o->status->open() && $o->expiresAt !== null && $o->expiresAt <= $now));
        usort($found, static fn (Order $a, Order $b): int => $a->expiresAt <=> $b->expiresAt);

        return array_slice($found, 0, $limit);
    }

    public function createdBetween(string $shopId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $found = array_values(array_filter($this->orders, static fn (Order $o): bool => $o->shopId === $shopId && $o->createdAt >= $start && $o->createdAt < $end));
        usort($found, static fn (Order $a, Order $b): int => $a->createdAt <=> $b->createdAt);

        return $found;
    }

    public function dueForReview(\DateTimeImmutable $before, int $limit): array
    {
        $ready = static fn (Order $o): ?\DateTimeImmutable => $o->deliveredAt ?? $o->shippedAt ?? $o->paidAt;
        $found = array_values(array_filter($this->orders, static fn (Order $o): bool => $o->status === OrderStatus::PAID && $o->reviewInvitedAt === null && ($ready($o) ?? $before->modify('+1 second')) <= $before));
        usort($found, static fn (Order $a, Order $b): int => $ready($a) <=> $ready($b));

        return array_slice($found, 0, $limit);
    }
}
