<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

interface ProfileRepository
{
    public function save(string $shopId, string $name, string $currency): void;

    public function known(string $shopId): bool;

    public function connectPage(string $shopId, string $pageId, string $pageName, ?string $instagramId, ?string $instagramName): void;

    /** @return array{page_id: string, page_name: string, instagram_id: ?string, instagram_name: ?string}|null null when no Page is connected */
    public function page(string $shopId): ?array;
}
