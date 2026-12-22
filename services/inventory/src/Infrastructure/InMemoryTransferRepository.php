<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\TransferRepository;
use Gnango\Inventory\Domain\Transfer;

final class InMemoryTransferRepository implements TransferRepository
{
    /** @var array<string, Transfer> */
    private array $transfers = [];

    public function add(Transfer $transfer): void
    {
        $this->transfers[$transfer->id] = $transfer;
    }

    public function search(string $shopId, ?string $after, int $limit): array
    {
        $found = array_values(array_filter($this->transfers, static fn (Transfer $t): bool => $t->shopId === $shopId && ($after === null || $t->id < $after)));
        usort($found, static fn (Transfer $a, Transfer $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, $limit);
    }
}
