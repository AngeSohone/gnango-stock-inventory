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
    ) {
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
