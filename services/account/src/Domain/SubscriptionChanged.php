<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;

/** Plan, period, features or payout accounts of a shop: always the whole state, so a consumer only keeps the newest. */
final readonly class SubscriptionChanged implements DomainEvent, Versioned
{
    public function __construct(
        public string $shopId,
        public int $version,
        public Plan $plan,
        public SubscriptionStatus $status,
        public ?\DateTimeImmutable $endsAt,
        public ?string $stripeAccountId,
        public ?string $spiMerchantId,
        public ?string $paypalMerchantId,
    ) {
    }

    public function type(): string
    {
        return 'account.subscription.changed.v1';
    }

    public function subject(): string
    {
        return $this->shopId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return [
            'shop_id' => $this->shopId,
            'plan' => $this->plan->value,
            'status' => $this->status->value,
            'ends_at' => $this->endsAt?->format(\DATE_ATOM),
            'features' => $this->plan->features(),
            'max_users' => $this->plan->maxUsers(),
            'max_products' => $this->plan->maxProducts(),
            'stripe_account_id' => $this->stripeAccountId,
            'spi_merchant_id' => $this->spiMerchantId,
            'paypal_merchant_id' => $this->paypalMerchantId,
        ];
    }
}
