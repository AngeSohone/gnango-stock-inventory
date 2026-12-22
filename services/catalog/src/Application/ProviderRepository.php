<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Provider;

interface ProviderRepository
{
    public function add(Provider $provider): void;

    public function update(Provider $provider): void;

    public function get(string $shopId, string $id): ?Provider;

    /** @return list<Provider> */
    public function search(string $shopId, ?string $query, ?string $after, int $limit): array;
}
