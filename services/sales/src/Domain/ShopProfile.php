<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** What sales knows of a shop, from account events: identity, market, plan, payout accounts, delivery fees, how the owner is paid directly. Minor units. */
final class ShopProfile
{
    public const ANALYTICS = 'analytics';
    private const PAY_ON_DELIVERY_COUNTRIES = ['CI'];

    /**
     * @param list<string>         $features
     * @param array<string, mixed> $manualPayments {paypal, bank: {holder, account, bic, name}, paypal_merchant_id}
     */
    public function __construct(
        public readonly string $shopId,
        public string $name = '',
        public ?Currency $currency = null,
        public ?string $country = null,
        public ?Market $market = null,
        public array $features = [],
        public bool $blocked = false,
        public ?\DateTimeImmutable $planEndsAt = null,
        public int $subscriptionVersion = 0,
        public ?string $stripeAccountId = null,
        public ?string $spiMerchantId = null,
        public int $deliveryFee = 0,
        public ?int $freeDeliveryFrom = null,
        public ?int $expressFee = null,
        public int $taxBp = 0,
        public ?string $logo = null,
        public ?string $slug = null,
        public array $manualPayments = [],
    ) {
    }

    /** The connected PayPal merchant (kept with the manual payments account sends). */
    public function paypalMerchantId(): ?string
    {
        $merchant = $this->manualPayments['paypal_merchant_id'] ?? null;

        return is_string($merchant) && $merchant !== '' ? $merchant : null;
    }

    /** Europe: the customer gives an email, and gets the order's emails (received, shipped). */
    public function collectsEmail(): bool
    {
        return $this->market === Market::EUROPE;
    }

    public function offersPayOnDelivery(): bool
    {
        return in_array($this->country ?? '', self::PAY_ON_DELIVERY_COUNTRIES, true);
    }

    public function ready(): bool
    {
        return $this->currency !== null && $this->name !== '';
    }

    public function closed(\DateTimeImmutable $now): bool
    {
        return $this->blocked || ($this->planEndsAt !== null && $now >= $this->planEndsAt);
    }

    /** The delivery fee of an order, computed here and never taken from the client (null: no fee). */
    public function deliveryFeeFor(Money $subtotal, DeliveryOption $option = DeliveryOption::STANDARD): ?Money
    {
        if ($this->currency === null || $subtotal->currency !== $this->currency) {
            return null;
        }
        if ($option === DeliveryOption::EXPRESS) {
            if ($this->expressFee === null || $this->expressFee <= 0) {
                throw new SalesError('this shop does not offer express delivery', 'EXPRESS_UNAVAILABLE');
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

    /** Connected PayPal, shop live, and a currency PayPal handles (it has no CFA franc). */
    public function paypalCheckoutOpen(\DateTimeImmutable $now): bool
    {
        return !$this->closed($now) && $this->paypalMerchantId() !== null && in_array($this->currency, [Currency::EUR, Currency::USD], true);
    }

    /**
     * PayPal and bank transfer, once the owner gave the details (their own money: no approval).
     *
     * @return list<PaymentMethod>
     */
    public function manualMethods(\DateTimeImmutable $now): array
    {
        if ($this->closed($now)) {
            return [];
        }
        $methods = [];
        $paypal = $this->manualPayments['paypal'] ?? null;
        if (is_string($paypal) && $paypal !== '') {
            $methods[] = PaymentMethod::PAYPAL;
        }
        $bank = $this->manualPayments['bank'] ?? null;
        if (is_array($bank) && ($bank['account'] ?? '') !== '') {
            $methods[] = PaymentMethod::BANK_TRANSFER;
        }

        return $methods;
    }

    /**
     * The methods a customer may pay this shop with online: none until its payouts are approved, so no money is ever taken for a
     * shop that has no checked account to receive it (ADR-0010: SPI in the UEMOA, card elsewhere, both in an approved UEMOA shop).
     *
     * @return list<PaymentMethod>
     */
    public function onlineMethods(\DateTimeImmutable $now): array
    {
        if ($this->closed($now) || $this->market === null) {
            return [];
        }
        $wanted = $this->market === Market::UEMOA ? [PaymentMethod::SPI, PaymentMethod::CARD] : [PaymentMethod::CARD];

        return array_values(array_filter($wanted, fn (PaymentMethod $m): bool => in_array($m->payoutFeature(), $this->features, true)));
    }
}
