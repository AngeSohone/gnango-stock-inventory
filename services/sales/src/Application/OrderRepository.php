<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Order;

interface OrderRepository
{
    public function add(Order $order): void;

    /** Writes the status, payment and version of an order that already exists (its lines never change). */
    public function update(Order $order): void;

    /** `$lock` holds the row until the end of the transaction: an order is paid or cancelled once. */
    public function get(string $shopId, string $id, bool $lock = false): ?Order;

    /** @return list<Order> newest first */
    public function list(string $shopId, int $limit): array;
}
