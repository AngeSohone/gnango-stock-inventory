<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** What sales knows of a shop: name and currency from account, and its own selling settings. Amounts are minor units. */
final readonly class ShopProfile
{
    /** @param array{holder?: string, account?: string, bic?: string}|null $bank */
    public function __construct(
        public string $shopId,
        public string $name,
        public Currency $currency,
        public int $taxBp = 0,
        public int $deliveryFee = 0,
        public ?int $freeDeliveryFrom = null,
        public ?int $expressFee = null,
        public ?string $paypal = null,
        public ?array $bank = null,
        public ?string $stripeAccountId = null,
        public ?string $paypalMerchantId = null,
        public ?string $spiMerchantId = null,
        /** @var list<string>|null what the plan includes; null while account has not told (then nothing is restricted) */
        public ?array $features = null,
        public bool $blocked = false,
        public int $subscriptionVersion = 0,
        /** version of account.shop.updated.v1 applied last: a late event is ignored */
        public int $profileVersion = 0,
    ) {
    }

    public const ANALYTICS = 'analytics';

    /** Whether the plan includes a feature (everything, until account tells the plan). */
    public function allows(string $feature): bool
    {
        return $this->features === null || in_array($feature, $this->features, true);
    }

    public function withNameAndCurrency(string $name, Currency $currency): self
    {
        return new self($this->shopId, $name, $currency, $this->taxBp, $this->deliveryFee, $this->freeDeliveryFrom, $this->expressFee, $this->paypal, $this->bank, $this->stripeAccountId, $this->paypalMerchantId, $this->spiMerchantId, $this->features, $this->blocked, $this->subscriptionVersion, $this->profileVersion);
    }

    /** @param array{holder?: string, account?: string, bic?: string}|null $bank */
    public function withSettings(int $taxBp, int $deliveryFee, ?int $freeDeliveryFrom, ?int $expressFee, ?string $paypal, ?array $bank): self
    {
        return new self($this->shopId, $this->name, $this->currency, $taxBp, $deliveryFee, $freeDeliveryFrom, $expressFee, $paypal, $bank, $this->stripeAccountId, $this->paypalMerchantId, $this->spiMerchantId, $this->features, $this->blocked, $this->subscriptionVersion, $this->profileVersion);
    }

    /**
     * What account announced (the source of truth): name, currency and the selling settings, at a version.
     *
     * @param array{holder?: string, account?: string, bic?: string}|null $bank
     */
    public function withAccountProfile(string $name, Currency $currency, int $taxBp, int $deliveryFee, ?int $freeDeliveryFrom, ?int $expressFee, ?string $paypal, ?array $bank, int $version): self
    {
        return new self($this->shopId, $name, $currency, $taxBp, $deliveryFee, $freeDeliveryFrom, $expressFee, $paypal, $bank, $this->stripeAccountId, $this->paypalMerchantId, $this->spiMerchantId, $this->features, $this->blocked, $this->subscriptionVersion, $version);
    }

    /** @param list<string>|null $features */
    public function withBilling(?string $stripeAccountId, ?string $paypalMerchantId, ?string $spiMerchantId, ?array $features, bool $blocked, int $version): self
    {
        return new self($this->shopId, $this->name, $this->currency, $this->taxBp, $this->deliveryFee, $this->freeDeliveryFrom, $this->expressFee, $this->paypal, $this->bank, $stripeAccountId, $paypalMerchantId, $spiMerchantId, $features, $blocked, $version, $this->profileVersion);
    }

    /** The delivery fee, computed here and never taken from the client (null: nothing to charge). */
    public function deliveryFeeFor(Money $subtotal, DeliveryOption $option): ?Money
    {
        if ($option === DeliveryOption::EXPRESS) {
            if ($this->expressFee === null || $this->expressFee <= 0) {
                throw new InvalidValue('this shop does not offer express delivery', 'delivery_option');
            }

            return new Money($this->expressFee, $this->currency); // express is never free
        }
        if ($this->deliveryFee <= 0) {
            return null;
        }
        if ($this->freeDeliveryFrom !== null && $subtotal->amount >= $this->freeDeliveryFrom) {
            return null;
        }

        return new Money($this->deliveryFee, $this->currency);
    }

    /** @return list<PaymentMethod> PayPal and bank transfer, once the owner gave the details (their own money: no approval) */
    public function manualMethods(): array
    {
        $methods = [];
        if ($this->paypal !== null) {
            $methods[] = PaymentMethod::PAYPAL;
        }
        if (($this->bank['account'] ?? '') !== '') {
            $methods[] = PaymentMethod::BANK_TRANSFER;
        }

        return $methods;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'currency' => $this->currency->value,
            'tax_rate' => $this->taxBp / 100,
            'delivery_fee' => $this->deliveryFee,
            'free_delivery_from' => $this->freeDeliveryFrom,
            'express_fee' => $this->expressFee,
            'paypal' => $this->paypal,
            'bank' => $this->bank,
        ];
    }
}
