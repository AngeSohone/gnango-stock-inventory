<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\SequenceRepository;

final class InMemorySequenceRepository implements SequenceRepository
{
    /** @var array<string, int> */
    private array $counters = [];

    public function next(string $shopId, string $name, int $year): int
    {
        $key = "{$shopId}|{$name}|{$year}";

        return $this->counters[$key] = ($this->counters[$key] ?? 0) + 1;
    }
}
