<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

final readonly class ShopCreated extends ShopEvent
{
    /**
     * @param list<string> $productTypes
     * @param list<string> $languages
     */
    public function __construct(
        string $shopId,
        public string $name,
        public string $currency,
        public string $country,
        public Market $market,
        public string $slug,
        public int $taxBp,
        public array $productTypes,
        public array $languages,
        public ?string $ownerUserId,
    ) {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.shop.created.v1';
    }

    public function data(): array
    {
        return [
            'shop_id' => $this->shopId,
            'name' => $this->name,
            'currency' => $this->currency,
            'country' => $this->country,
            'market' => $this->market->value,
            'slug' => $this->slug,
            'tax_rate' => Rates::format($this->taxBp),
            'product_types' => $this->productTypes,
            'languages' => $this->languages,
            'owner_user_id' => $this->ownerUserId,
        ];
    }
}
