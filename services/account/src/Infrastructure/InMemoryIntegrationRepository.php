<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\IntegrationRepository;
use Gnango\Account\Domain\PlatformIntegration;
use Gnango\Account\Domain\Provider;

final class InMemoryIntegrationRepository implements IntegrationRepository
{
    /** @var array<string, PlatformIntegration> */
    private array $stored = [];

    public function all(): array
    {
        return $this->stored;
    }

    public function get(Provider $provider): ?PlatformIntegration
    {
        return $this->stored[$provider->value] ?? null;
    }

    public function save(PlatformIntegration $integration): void
    {
        $this->stored[$integration->provider->value] = $integration;
    }
}
