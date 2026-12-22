<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;

/** An administrator changed a platform integration: which fields, never their values. Platform-level, it belongs to no shop. */
final readonly class IntegrationConfigured implements DomainEvent, Versioned
{
    /** @param list<string> $changedFields */
    public function __construct(public string $integrationId, public int $version, public Provider $provider, public IntegrationEnvironment $environment, public bool $enabled, public array $changedFields, public string $by)
    {
    }

    public function type(): string
    {
        return 'account.platform_integration.configured.v1';
    }

    public function subject(): string
    {
        return $this->integrationId;
    }

    public function shopId(): ?string
    {
        return null;
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return ['provider' => $this->provider->value, 'environment' => $this->environment->value, 'enabled' => $this->enabled, 'changed_fields' => $this->changedFields, 'by' => $this->by];
    }
}
