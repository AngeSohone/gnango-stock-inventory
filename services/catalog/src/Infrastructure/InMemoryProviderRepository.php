<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\ProviderRepository;
use Gnango\Catalog\Domain\Provider;

final class InMemoryProviderRepository implements ProviderRepository
{
    /** @var array<string, Provider> */
    private array $providers = [];

    public function add(Provider $provider): void
    {
        $this->providers[$provider->id] = $provider;
    }

    public function update(Provider $provider): void
    {
        $this->providers[$provider->id] = $provider;
    }

    public function get(string $shopId, string $id): ?Provider
    {
        $provider = $this->providers[$id] ?? null;

        return $provider !== null && $provider->shopId === $shopId ? $provider : null;
    }

    public function search(string $shopId, ?string $query, ?string $after, int $limit): array
    {
        $mine = array_values(array_filter($this->providers, static fn (Provider $p): bool => $p->shopId === $shopId));
        usort($mine, static fn (Provider $a, Provider $b): int => $a->id <=> $b->id);
        $term = mb_strtolower(trim((string) $query));
        if ($term !== '') {
            $mine = array_values(array_filter($mine, static fn (Provider $p): bool => str_contains(mb_strtolower(implode(' ', array_filter($p->text()))), $term)));
        } elseif ($after !== null) {
            $mine = array_values(array_filter($mine, static fn (Provider $p): bool => $p->id > $after));
        }

        return array_slice($mine, 0, $limit);
    }
}
