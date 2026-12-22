<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\PlatformIntegration;
use Gnango\Account\Domain\Provider;

/** Platform-level (no shop, no row-level security): only administrators reach it through the API. */
interface IntegrationRepository
{
    /** @return array<string, PlatformIntegration> by provider value, the configured ones only */
    public function all(): array;

    public function get(Provider $provider): ?PlatformIntegration;

    /** Inserts or updates; the version it carries is the new one. */
    public function save(PlatformIntegration $integration): void;
}
