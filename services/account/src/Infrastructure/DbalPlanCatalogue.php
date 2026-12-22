<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Account\Application\PlanCatalogue;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\PlanSpec;

/** `plan_settings` holds what an administrator edited; a plan never edited keeps the code's defaults. Read once per request. */
final class DbalPlanCatalogue implements PlanCatalogue
{
    /** @var array<string, PlanSpec>|null */
    private ?array $loaded = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function spec(Plan $plan): PlanSpec
    {
        return $this->specs()[$plan->value];
    }

    public function all(): array
    {
        return array_values($this->specs());
    }

    public function save(PlanSpec $spec, string $by): void
    {
        $data = json_encode(['features' => $spec->features, 'max_users' => $spec->maxUsers, 'max_products' => $spec->maxProducts, 'prices' => $spec->prices === [] ? new \stdClass() : $spec->prices], JSON_THROW_ON_ERROR);
        $this->connection->executeStatement(
            'INSERT INTO plan_settings (plan, data, updated_by, updated_at) VALUES (?, ?::jsonb, ?, now())
             ON CONFLICT (plan) DO UPDATE SET data = EXCLUDED.data, updated_by = EXCLUDED.updated_by, updated_at = now()',
            [$spec->plan->value, $data, $by],
        );
        $this->loaded = null;
    }

    /** @return array<string, PlanSpec> */
    private function specs(): array
    {
        if ($this->loaded !== null) {
            return $this->loaded;
        }
        $specs = [];
        foreach (Plan::cases() as $plan) {
            $specs[$plan->value] = $plan->defaults();
        }
        foreach ($this->connection->fetchAllAssociative('SELECT plan, data FROM plan_settings') as $row) {
            $plan = Plan::tryFrom((string) $row['plan']);
            if ($plan === null) {
                continue; // a plan this code does not know (older or newer): the defaults stay
            }
            /** @var array{features?: list<string>, max_users?: int|null, max_products?: int|null, prices?: array<string, int>} $data */
            $data = json_decode((string) $row['data'], true, 8, JSON_THROW_ON_ERROR);
            $specs[$plan->value] = new PlanSpec($plan, array_values(array_intersect(Plan::FEATURES, $data['features'] ?? [])), $data['max_users'] ?? null, $data['max_products'] ?? null, array_map('intval', $data['prices'] ?? []));
        }

        return $this->loaded = $specs;
    }
}
