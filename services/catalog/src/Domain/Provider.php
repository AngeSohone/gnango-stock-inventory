<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

/** Who the shop buys from (supply history lives in inventory). */
final class Provider extends AggregateRoot
{
    private const LIMITS = ['name' => 120, 'contact_name' => 120, 'phone' => 32, 'email' => 254, 'address' => 300, 'payment_terms' => 120, 'notes' => 1000];

    /** @param array<string, ?string> $text */
    private function __construct(public readonly string $id, public readonly string $shopId, private array $text, private int $leadTimeDays, private bool $active, private int $version)
    {
    }

    /** @param array<string, mixed> $details */
    public static function create(string $shopId, string $name, array $details = []): self
    {
        $provider = new self(Ids::new(), $shopId, array_fill_keys(array_keys(self::LIMITS), null), 7, true, 1);
        $provider->apply(['name' => $name] + $details);
        $provider->record(new ProviderChanged($provider->id, $shopId, 1, $provider->name(), $provider->leadTimeDays, true, true));

        return $provider;
    }

    /** @param array<string, ?string> $text */
    public static function restore(string $id, string $shopId, array $text, int $leadTimeDays, bool $active, int $version): self
    {
        return new self($id, $shopId, $text, $leadTimeDays, $active, $version);
    }

    /** @param array<string, mixed> $changes */
    public function update(array $changes): void
    {
        $this->apply($changes);
        ++$this->version;
        $this->record(new ProviderChanged($this->id, $this->shopId, $this->version, $this->name(), $this->leadTimeDays, $this->active, false));
    }

    /** @param array<string, mixed> $changes */
    private function apply(array $changes): void
    {
        foreach ($changes as $key => $value) {
            if (isset(self::LIMITS[$key])) {
                $this->text[$key] = Text::clean(is_string($value) || $value === null ? $value : throw new CatalogError("{$key} must be text", 'INVALID_VALUE', $key), $key, self::LIMITS[$key], $key === 'name');
            } elseif ($key === 'lead_time_days') {
                if (!is_int($value) || $value < 0 || $value > 365) {
                    throw new CatalogError('lead time must be 0-365 days', 'INVALID_LEAD_TIME', 'lead_time_days');
                }
                $this->leadTimeDays = $value;
            } elseif ($key === 'active') {
                $this->active = (bool) $value;
            } else {
                throw new CatalogError("unknown provider field {$key}", 'UNKNOWN_FIELD', (string) $key);
            }
        }
    }

    public function name(): string
    {
        return (string) $this->text['name'];
    }

    public function active(): bool
    {
        return $this->active;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function leadTimeDays(): int
    {
        return $this->leadTimeDays;
    }

    /** @return array<string, ?string> */
    public function text(): array
    {
        return $this->text;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id] + $this->text + ['lead_time_days' => $this->leadTimeDays, 'active' => $this->active, 'version' => $this->version];
    }
}
