<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\Versioned;

/** The whole profile of the shop, versioned: a consumer keeps the newest and builds its own view (sales: VAT, delivery, manual payments). */
final readonly class ShopUpdated extends ShopEvent implements Versioned
{
    /**
     * @param list<string>         $languages
     * @param list<string>         $productTypes
     * @param array<string, mixed> $manualPayments
     */
    public function __construct(
        string $shopId,
        public int $version,
        public string $name,
        public string $slug,
        public string $currency,
        public string $country,
        public Market $market,
        public int $taxBp,
        public array $languages,
        public int $returnWindowDays,
        public int $deliveryFee,
        public ?int $freeDeliveryFrom,
        public ?int $expressFee,
        public array $productTypes,
        public ?string $logo,
        public array $manualPayments,
    ) {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.shop.updated.v1';
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return [
            'shop_id' => $this->shopId,
            'name' => $this->name,
            'slug' => $this->slug,
            'currency' => $this->currency,
            'country' => $this->country,
            'market' => $this->market->value,
            'tax_rate' => Rates::format($this->taxBp),
            'languages' => $this->languages,
            'return_window_days' => $this->returnWindowDays,
            'delivery_fee' => $this->deliveryFee,
            'free_delivery_from' => $this->freeDeliveryFrom,
            'express_fee' => $this->expressFee,
            'product_types' => $this->productTypes,
            'logo' => $this->logo,
            'manual_payments' => $this->manualPayments === [] ? new \stdClass() : $this->manualPayments,
        ];
    }
}
