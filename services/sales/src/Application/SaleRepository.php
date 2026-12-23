<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Sale;

interface SaleRepository
{
    public function add(Sale $sale): void;

    public function get(string $shopId, string $id): ?Sale;

    public function forOrder(string $shopId, string $orderId): ?Sale;

    /** A receipt is shared by its token: system unit of work, read only. */
    public function byToken(string $token): ?Sale;

    /** @return list<Sale> newest first */
    public function search(string $shopId, ?Channel $channel, ?string $customerId, ?string $after, int $limit): array;

    /** @return list<Sale> sales paid with `$start <= paid_at < $end`, oldest first */
    public function between(string $shopId, \DateTimeImmutable $start, \DateTimeImmutable $end): array;
}
