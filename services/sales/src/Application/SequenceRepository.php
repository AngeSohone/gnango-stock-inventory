<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

interface SequenceRepository
{
    /** The next number of a counter (per shop, name and year), gap-free inside the transaction that uses it. */
    public function next(string $shopId, string $name, int $year): int;
}
