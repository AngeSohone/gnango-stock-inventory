<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\ProfileRepository;

final class InMemoryProfileRepository implements ProfileRepository
{
    /** @var array<string, array{name: string, currency: string, page: array{page_id: string, page_name: string, instagram_id: ?string, instagram_name: ?string}|null}> */
    private array $profiles = [];

    public function save(string $shopId, string $name, string $currency): void
    {
        $this->profiles[$shopId] = ['name' => $name, 'currency' => $currency, 'page' => $this->profiles[$shopId]['page'] ?? null];
    }

    public function known(string $shopId): bool
    {
        return isset($this->profiles[$shopId]);
    }

    public function connectPage(string $shopId, string $pageId, string $pageName, ?string $instagramId, ?string $instagramName): void
    {
        $this->profiles[$shopId]['page'] = ['page_id' => $pageId, 'page_name' => $pageName, 'instagram_id' => $instagramId, 'instagram_name' => $instagramName];
    }

    public function page(string $shopId): ?array
    {
        return $this->profiles[$shopId]['page'] ?? null;
    }
}
