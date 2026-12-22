<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Category;
use Gnango\Catalog\Domain\ProductTypes;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Messaging\AsEventHandler;

/**
 * account opened a shop, or changed it: catalog keeps its currency and gives it one category per product type chosen (never
 * duplicated, never removed). The delivery runs in one transaction scoped to that shop.
 */
#[AsEventHandler('account.shop.created.v1')]
#[AsEventHandler('account.shop.updated.v1')]
final readonly class OnShopCreated
{
    public function __construct(private ShopSettingsRepository $settings, private ?CategoryRepository $categories = null, private ?EventBus $events = null)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        if (!is_array($data) || !is_string($data['shop_id'] ?? null) || !is_string($data['name'] ?? null) || !is_string($data['currency'] ?? null)) {
            throw new InvalidValue('an account.shop event without shop_id, name and currency');
        }
        $this->settings->save($data['shop_id'], $data['name'], $data['currency'], is_string($data['tax_rate'] ?? null) ? $data['tax_rate'] : null);
        $this->ensureCategories($data['shop_id'], $data);
    }

    /** @param array<string, mixed> $data */
    private function ensureCategories(string $shopId, array $data): void
    {
        if ($this->categories === null || $this->events === null) {
            return;
        }
        $types = array_values(array_filter(is_array($data['product_types'] ?? null) ? $data['product_types'] : [], static fn (mixed $t): bool => is_string($t) && in_array($t, ProductTypes::ALL, true)));
        if ($types === []) {
            return;
        }
        $language = is_array($data['languages'] ?? null) && is_string($data['languages'][0] ?? null) ? $data['languages'][0] : 'fr';
        $categories = $this->categories->all($shopId);
        foreach ($types as $type) {
            foreach ($categories as $existing) {
                if ($existing->productType() === $type) {
                    continue 2;
                }
            }
            $name = ProductTypes::categoryName($type, $language);
            foreach ($categories as $same) {
                if ($same->parentId === null && mb_strtolower($same->name()) === mb_strtolower($name)) {
                    // the owner already made it: just give it the type
                    $same->typed($type);
                    $this->categories->update($same);
                    $this->events->publish($same->pullEvents());
                    continue 2;
                }
            }
            $category = Category::create($shopId, $name, null, $type);
            $this->categories->add($category);
            $this->events->publish($category->pullEvents());
            $categories[] = $category;
        }
    }
}
