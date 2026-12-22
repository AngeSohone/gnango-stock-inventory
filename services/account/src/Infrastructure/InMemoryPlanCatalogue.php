<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\PlanCatalogue;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\PlanSpec;

/** The defaults, plus what an administrator saved during the process (dev and tests). */
final class InMemoryPlanCatalogue implements PlanCatalogue
{
    /** @var array<string, PlanSpec> */
    private array $saved = [];

    public function spec(Plan $plan): PlanSpec
    {
        return $this->saved[$plan->value] ?? $plan->defaults();
    }

    public function all(): array
    {
        return array_map($this->spec(...), Plan::cases());
    }

    public function save(PlanSpec $spec, string $by): void
    {
        $this->saved[$spec->plan->value] = $spec;
    }
}
