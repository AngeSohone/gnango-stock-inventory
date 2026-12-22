<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\AggregateRoot;

/**
 * The credentials Gnango itself holds for a payment or social-network API, set by platform administrators only. Secrets are
 * write-only: the aggregate keeps them sealed and shows a masked hint; a clear value never gets here.
 */
final class PlatformIntegration extends AggregateRoot
{
    private const NAMESPACE = '6b1f7c1e-2f43-4c55-9a0e-6f1c2d9b0a10';

    /**
     * @param array<string, string>       $settings
     * @param array<string, SealedSecret> $secrets
     */
    public function __construct(
        public readonly Provider $provider,
        private IntegrationEnvironment $environment = IntegrationEnvironment::SANDBOX,
        private bool $enabled = false,
        private array $settings = [],
        private array $secrets = [],
        private int $version = 0,
        private ?\DateTimeImmutable $updatedAt = null,
        private ?string $updatedBy = null,
    ) {
    }

    public function id(): string
    {
        // a name-based (version 5) UUID: the same provider always has the same id
        $hash = sha1(hex2bin(str_replace('-', '', self::NAMESPACE)).$this->provider->value);

        return sprintf('%s-%s-%x-%x-%s', substr($hash, 0, 8), substr($hash, 8, 4), (hexdec(substr($hash, 12, 4)) & 0x0FFF) | 0x5000, (hexdec(substr($hash, 16, 4)) & 0x3FFF) | 0x8000, substr($hash, 20, 12));
    }

    public function environment(): IntegrationEnvironment
    {
        return $this->environment;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /** @return array<string, string> */
    public function settings(): array
    {
        return $this->settings;
    }

    /** @return array<string, SealedSecret> */
    public function secrets(): array
    {
        return $this->secrets;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function updatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function updatedBy(): ?string
    {
        return $this->updatedBy;
    }

    /** @return list<string> required fields not set yet */
    public function missing(): array
    {
        $missing = [];
        foreach (Providers::fields($this->provider) as $field) {
            $set = $field->secret ? isset($this->secrets[$field->name]) : isset($this->settings[$field->name]);
            if ($field->required && !$set) {
                $missing[] = $field->name;
            }
        }

        return $missing;
    }

    /**
     * A partial change. A null value clears an optional field. Values are already validated (and secrets sealed).
     *
     * @param array<string, ?string>       $settings
     * @param array<string, ?SealedSecret> $secrets
     */
    public function configure(string $by, \DateTimeImmutable $at, ?IntegrationEnvironment $environment = null, array $settings = [], array $secrets = [], ?bool $enabled = null): void
    {
        $changed = [];
        if ($environment !== null && $environment !== $this->environment) {
            $this->environment = $environment;
            $changed[] = 'environment';
        }
        foreach ($settings as $name => $value) {
            if (Providers::field($this->provider, $name)->secret) {
                throw new InvalidIntegration("{$name} is a secret", $name);
            }
            $this->applySetting($name, $value, $changed);
        }
        foreach ($secrets as $name => $sealed) {
            if (!Providers::field($this->provider, $name)->secret) {
                throw new InvalidIntegration("{$name} is not a secret", $name);
            }
            $this->applySecret($name, $sealed, $changed);
        }
        $this->checkEnvironment();
        if ($enabled !== null && $enabled !== $this->enabled) {
            $this->enabled = $enabled;
            $changed[] = 'enabled';
        }
        if ($this->enabled && $this->missing() !== []) {
            throw new IntegrationIncomplete("cannot enable {$this->provider->value}: missing ".implode(', ', $this->missing()), $this->missing());
        }
        if ($changed === []) {
            return;
        }
        ++$this->version;
        $this->updatedAt = $at;
        $this->updatedBy = $by;
        $this->record(new IntegrationConfigured($this->id(), $this->version, $this->provider, $this->environment, $this->enabled, $changed, $by));
    }

    /** @param list<string> $changed */
    private function applySetting(string $name, ?string $value, array &$changed): void
    {
        if ($value === null) {
            if (Providers::field($this->provider, $name)->required) {
                throw new InvalidIntegration("{$name} is required and cannot be cleared", $name);
            }
            if (isset($this->settings[$name])) {
                unset($this->settings[$name]);
                $changed[] = $name;
            }

            return;
        }
        if (($this->settings[$name] ?? null) !== $value) {
            $this->settings[$name] = $value;
            $changed[] = $name;
        }
    }

    /** @param list<string> $changed */
    private function applySecret(string $name, ?SealedSecret $sealed, array &$changed): void
    {
        if ($sealed === null) {
            if (Providers::field($this->provider, $name)->required) {
                throw new InvalidIntegration("{$name} is required and cannot be cleared", $name);
            }
            if (isset($this->secrets[$name])) {
                unset($this->secrets[$name]);
                $changed[] = $name;
            }

            return;
        }
        $this->secrets[$name] = $sealed; // a sealed value never equals the previous one (fresh nonce): always a change
        $changed[] = $name;
    }

    /** Stripe keys must all match the environment: test keys in sandbox, live keys in production. */
    private function checkEnvironment(): void
    {
        if ($this->provider !== Provider::STRIPE) {
            return;
        }
        $wantLive = $this->environment === IntegrationEnvironment::PRODUCTION;
        foreach (['publishable_key' => $this->settings['publishable_key'] ?? null, 'secret_key' => ($this->secrets['secret_key'] ?? null)?->hint] as $name => $text) {
            if ($text !== null && str_contains($text, '_live_') !== $wantLive) {
                throw new InvalidIntegration("{$name} does not match the {$this->environment->value} environment: enter the matching key", $name);
            }
        }
    }
}
