<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Gnango\Account\Application\IntegrationRepository;
use Gnango\Account\Domain\IntegrationEnvironment;
use Gnango\Account\Domain\PlatformIntegration;
use Gnango\Account\Domain\Provider;
use Gnango\Account\Domain\SealedSecret;

final readonly class DbalIntegrationRepository implements IntegrationRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function all(): array
    {
        $found = [];
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM platform_integrations') as $row) {
            $integration = $this->hydrate($row);
            $found[$integration->provider->value] = $integration;
        }

        return $found;
    }

    public function get(Provider $provider): ?PlatformIntegration
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM platform_integrations WHERE provider = ?', [$provider->value]);

        return $row === false ? null : $this->hydrate($row);
    }

    public function save(PlatformIntegration $integration): void
    {
        $secrets = [];
        foreach ($integration->secrets() as $name => $secret) {
            $secrets[$name] = ['ciphertext' => $secret->ciphertext, 'hint' => $secret->hint];
        }
        $this->connection->executeStatement(
            'INSERT INTO platform_integrations (provider, environment, enabled, settings, secrets, version, updated_by, updated_at)
             VALUES (?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?)
             ON CONFLICT (provider) DO UPDATE SET environment = EXCLUDED.environment, enabled = EXCLUDED.enabled, settings = EXCLUDED.settings,
                 secrets = EXCLUDED.secrets, version = EXCLUDED.version, updated_by = EXCLUDED.updated_by, updated_at = EXCLUDED.updated_at',
            [
                $integration->provider->value,
                $integration->environment()->value,
                $integration->enabled(),
                json_encode($integration->settings() === [] ? new \stdClass() : $integration->settings(), JSON_THROW_ON_ERROR),
                json_encode($secrets === [] ? new \stdClass() : $secrets, JSON_THROW_ON_ERROR),
                $integration->version(),
                $integration->updatedBy(),
                $integration->updatedAt()?->format('Y-m-d H:i:sP'),
            ],
            [2 => ParameterType::BOOLEAN],
        );
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): PlatformIntegration
    {
        $settings = json_decode((string) $row['settings'], true, 512, JSON_THROW_ON_ERROR);
        $secrets = [];
        foreach (json_decode((string) $row['secrets'], true, 512, JSON_THROW_ON_ERROR) as $name => $secret) {
            $secrets[(string) $name] = new SealedSecret((string) $secret['ciphertext'], (string) $secret['hint']);
        }

        return new PlatformIntegration(
            Provider::from((string) $row['provider']),
            IntegrationEnvironment::from((string) $row['environment']),
            (bool) $row['enabled'],
            is_array($settings) ? array_map('strval', $settings) : [],
            $secrets,
            (int) $row['version'],
            $row['updated_at'] === null ? null : new \DateTimeImmutable((string) $row['updated_at']),
            $row['updated_by'] === null ? null : (string) $row['updated_by'],
        );
    }
}
