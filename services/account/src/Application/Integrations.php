<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\IntegrationEnvironment;
use Gnango\Account\Domain\PlatformIntegration;
use Gnango\Account\Domain\Provider;
use Gnango\Account\Domain\Providers;
use Gnango\Account\Domain\SealedSecret;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** The credentials Gnango holds for payment and social-network APIs: platform administrators only. */
final readonly class Integrations
{
    public function __construct(private IntegrationRepository $integrations, private SecretBox $box, private EventBus $events, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    /** @return list<PlatformIntegration> every supported provider, configured or not (an unconfigured one has version 0) */
    public function list(Actor $actor): array
    {
        $actor->require(Permission::SHOPS_MANAGE);
        $stored = $this->unitOfWork->system(fn (): array => $this->integrations->all());

        return array_map(static fn (Provider $p): PlatformIntegration => $stored[$p->value] ?? new PlatformIntegration($p), Provider::cases());
    }

    public function get(Actor $actor, string $provider): PlatformIntegration
    {
        $actor->require(Permission::SHOPS_MANAGE);
        $key = self::provider($provider);

        return $this->unitOfWork->system(fn (): PlatformIntegration => $this->integrations->get($key) ?? new PlatformIntegration($key));
    }

    /**
     * @param array<string, ?string> $settings
     * @param array<string, ?string> $secrets
     */
    public function configure(Actor $actor, string $provider, ?int $expectedVersion, ?IntegrationEnvironment $environment = null, ?bool $enabled = null, array $settings = [], array $secrets = []): PlatformIntegration
    {
        $actor->require(Permission::SHOPS_MANAGE);
        $key = self::provider($provider);

        return $this->unitOfWork->system(function () use ($actor, $key, $expectedVersion, $environment, $enabled, $settings, $secrets): PlatformIntegration {
            $integration = $this->integrations->get($key) ?? new PlatformIntegration($key);
            if ($expectedVersion !== null && $expectedVersion !== $integration->version()) {
                throw new VersionConflict("the integration was modified (current version {$integration->version()})");
            }
            $target = $environment ?? $integration->environment();
            // validate in clear, then seal: a plaintext secret never reaches the aggregate or the database
            $cleanSettings = [];
            foreach ($settings as $name => $value) {
                $cleanSettings[$name] = $value === null ? null : Providers::check($key, $name, $value, $target);
            }
            $sealed = [];
            foreach ($secrets as $name => $value) {
                if ($value === null) {
                    $sealed[$name] = null;
                    continue;
                }
                $cleaned = Providers::check($key, $name, $value, $target);
                $sealed[$name] = new SealedSecret($this->box->seal($cleaned), Providers::mask($cleaned));
            }
            $integration->configure($actor->userId, $this->clock->now(), $environment, $cleanSettings, $sealed, $enabled);
            $this->integrations->save($integration);
            $this->events->publish($integration->pullEvents());

            return $integration;
        });
    }

    /**
     * Decrypted settings of an *enabled* integration, for the adapters that call the provider. Never exposed to users.
     *
     * @return ?array<string, string>
     */
    public function credentials(Provider $provider): ?array
    {
        // no row-level security on this table: it can be read inside another transaction (a connect call made while a shop is locked)
        $integration = $this->integrations->get($provider);
        if ($integration === null || !$integration->enabled()) {
            return null;
        }
        $values = $integration->settings();
        foreach ($integration->secrets() as $name => $secret) {
            $values[$name] = $this->box->open($secret->ciphertext);
        }

        return $values + ['environment' => $integration->environment()->value];
    }

    private static function provider(string $value): Provider
    {
        return Provider::tryFrom($value) ?? throw new NotFound("unknown integration '{$value}'");
    }
}
