<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

/** What an owner changes in the shop profile: only the fields given; a `clear*` flag removes an optional one. */
final readonly class ProfilePatch
{
    /**
     * @param list<string>|null                                                        $languages
     * @param array{holder: string, account: string, bic?: string, name?: string}|null $bank      raw input, checked by the shop
     */
    public function __construct(
        public ?string $name = null,
        public ?string $slug = null,
        public ?string $currency = null,
        public ?int $taxBp = null,
        public ?array $languages = null,
        public ?int $returnWindowDays = null,
        public ?int $deliveryFee = null,
        public ?int $freeDeliveryFrom = null,
        public bool $clearFreeDelivery = false,
        public ?int $expressFee = null,
        public bool $clearExpress = false,
        public ?string $logo = null,
        public bool $clearLogo = false,
        public ?string $paypal = null,
        public bool $clearPaypal = false,
        public ?array $bank = null,
        public bool $clearBank = false,
        public ?string $siret = null,
    ) {
    }
}
