<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** What a plan gives (features, limits) and costs (monthly price per currency, minor units). An administrator edits it. */
final readonly class PlanSpec
{
    /**
     * @param list<string>       $features
     * @param array<string, int> $prices   monthly, by currency code; none for the free demo
     */
    public function __construct(
        public Plan $plan,
        public array $features,
        public ?int $maxUsers,
        public ?int $maxProducts,
        public array $prices = [],
    ) {
    }

    public function price(Currency $currency): ?Money
    {
        return isset($this->prices[$currency->value]) ? new Money($this->prices[$currency->value], $currency) : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'plan' => $this->plan->value,
            'features' => $this->features,
            'max_users' => $this->maxUsers,
            'max_products' => $this->maxProducts,
            'trial_days' => $this->plan === Plan::STARTER ? Plan::TRIAL_DAYS : null,
            'prices' => array_map(static fn (string $c, int $minor): array => ['amount' => $minor, 'currency' => $c], array_keys($this->prices), array_values($this->prices)),
        ];
    }
}
