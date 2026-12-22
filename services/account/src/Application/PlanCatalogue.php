<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\PlanSpec;

/** The plans as the platform sells them: the defaults of the code, over which an administrator's edits apply. */
interface PlanCatalogue
{
    public function spec(Plan $plan): PlanSpec;

    /** @return list<PlanSpec> starter, standard, business */
    public function all(): array;

    public function save(PlanSpec $spec, string $by): void;
}
