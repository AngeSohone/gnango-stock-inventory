<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;

interface OrderRepository
{
    public function add(Order $order): void;

    /** Writes what changes in an order that already exists (status, payment, receipt, tracking, refund); its lines never change. */
    public function update(Order $order): void;

    /** `$lock` holds the row until the end of the transaction: an order is paid or refunded once. */
    public function get(string $shopId, string $id, bool $lock = false): ?Order;

    /** By the public link: the shop is not known yet, so this runs in a platform-level (system) transaction. */
    public function byToken(string $token, bool $lock = false): ?Order;

    /** @return list<Order> the orders paid in `[$from, $to)` that still stand (paid or shipped, not refunded), oldest first */
    public function paidBetween(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /** @return list<Order> the orders created in `[$from, $to)`, whatever their status, oldest first */
    public function createdBetween(string $shopId, \DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /** @return list<Order> newest first */
    public function list(string $shopId, ?OrderStatus $status, ?Channel $channel, ?string $customerId, int $limit): array;
}
