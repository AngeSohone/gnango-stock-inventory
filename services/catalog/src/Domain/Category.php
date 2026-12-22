<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

/** A shelf of the shop: at most two levels. */
final class Category extends AggregateRoot
{
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        private string $name,
        public readonly ?string $parentId,
        private ?string $productType,
        private int $version,
    ) {
    }

    public static function create(string $shopId, string $name, ?self $parent = null, ?string $productType = null): self
    {
        if ($parent !== null) {
            if ($parent->shopId !== $shopId) {
                throw new NotFound('parent category not found');
            }
            if ($parent->parentId !== null) {
                throw new CatalogError('categories have at most two levels', 'CATEGORY_TOO_DEEP', 'parent_id');
            }
        }
        $category = new self(Ids::new(), $shopId, (string) Text::clean($name, 'name', 80, true), $parent?->id, ProductTypes::check($productType), 1);
        $category->announce(1);

        return $category;
    }

    public static function restore(string $id, string $shopId, string $name, ?string $parentId, ?string $productType, int $version): self
    {
        return new self($id, $shopId, $name, $parentId, $productType, $version);
    }

    public function rename(string $name, ?string $productType = null): void
    {
        $this->name = (string) Text::clean($name, 'name', 80, true);
        if ($productType !== null) {
            $this->productType = ProductTypes::check($productType);
        }
        $this->announce(++$this->version);
    }

    /** Gives the category its type without renaming it (the owner had already made a category of that name). */
    public function typed(string $productType): void
    {
        $this->productType = ProductTypes::check($productType);
        $this->announce(++$this->version);
    }

    /** Announces the category as it is (`catalog.category.upserted.v1`). */
    public function republish(): void
    {
        $this->announce(++$this->version);
    }

    private function announce(int $version): void
    {
        $this->record(new CategoryUpserted($this->id, $this->shopId, $version, $this->name, $this->parentId));
    }

    public function name(): string
    {
        return $this->name;
    }

    public function productType(): ?string
    {
        return $this->productType;
    }

    public function version(): int
    {
        return $this->version;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'parent_id' => $this->parentId, 'product_type' => $this->productType, 'version' => $this->version];
    }
}
