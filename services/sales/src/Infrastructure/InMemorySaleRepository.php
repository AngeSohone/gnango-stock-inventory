<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\SaleRepository;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Sale;

final class InMemorySaleRepository implements SaleRepository
{
    /** @var array<string, Sale> */
    private array $sales = [];

    public function add(Sale $sale): void
    {
        $this->sales[$sale->id] = $sale;
    }

    public function get(string $shopId, string $id): ?Sale
    {
        $s = $this->sales[$id] ?? null;

        return $s !== null && $s->shopId === $shopId ? $s : null;
    }

    public function forOrder(string $shopId, string $orderId): ?Sale
    {
        foreach ($this->sales as $s) {
            if ($s->shopId === $shopId && $s->orderId === $orderId) {
                return $s;
            }
        }

        return null;
    }

    public function byToken(string $token): ?Sale
    {
        foreach ($this->sales as $s) {
            if ($token !== '' && $s->token === $token) {
                return $s;
            }
        }

        return null;
    }

    public function search(string $shopId, ?Channel $channel, ?string $customerId, ?string $after, int $limit): array
    {
        $found = array_values(array_filter($this->sales, static fn (Sale $s): bool => $s->shopId === $shopId
            && ($channel === null || $s->channel === $channel)
            && ($customerId === null || $s->buyer->customerId === $customerId)
            && ($after === null || $s->id < $after)));
        usort($found, static fn (Sale $a, Sale $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, $limit);
    }

    public function between(string $shopId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $found = array_values(array_filter($this->sales, static fn (Sale $s): bool => $s->shopId === $shopId && $s->paidAt >= $start && $s->paidAt < $end));
        usort($found, static fn (Sale $a, Sale $b): int => $a->paidAt <=> $b->paidAt);

        return $found;
    }
}
