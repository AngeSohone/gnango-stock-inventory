<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;

interface OrderRepository
{
    public function add(Order $order): void;

    /**
     * Writes the order and adds one to its version.
     *
     * @throws \Gnango\Kernel\Error\VersionConflict modified by someone else
     */
    public function save(Order $order): void;

    public function get(string $shopId, string $id, bool $lock = false): ?Order;

    /** Public pages know an order by its token only: system unit of work, read only. */
    public function byToken(string $token): ?Order;

    public function byCourierToken(string $token): ?Order;

    /** @return list<Order> newest first */
    public function search(string $shopId, ?OrderStatus $status, ?Channel $channel, ?string $customerId, ?string $after, int $limit): array;

    /** @return list<Order> open orders past their payment deadline, of every shop (system unit of work) */
    public function overdue(\DateTimeImmutable $now, int $limit): array;

    /** @return list<Order> orders (carts) placed with `$start <= created_at < $end`, whatever their status */
    public function createdBetween(string $shopId, \DateTimeImmutable $start, \DateTimeImmutable $end): array;

    /** @return list<Order> paid orders not yet invited to review whose delivery (or payment) is older than `$before`, of every shop (system unit of work) */
    public function dueForReview(\DateTimeImmutable $before, int $limit): array;
}
