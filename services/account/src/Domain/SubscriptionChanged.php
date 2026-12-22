<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\Versioned;

/** Plan, period, features or payout accounts of a shop: always the whole state, so a consumer only keeps the newest. */
final readonly class SubscriptionChanged extends ShopEvent implements Versioned
{
    /** @param list<string> $features what the shop can use right now (none while it is blocked) */
    public function __construct(
        string $shopId,
        public int $version,
        public Plan $plan,
        public SubscriptionStatus $status,
        public ?\DateTimeImmutable $endsAt,
        public array $features,
        public ?int $maxUsers,
        public ?int $maxProducts,
        public ?string $stripeAccountId,
        public ?string $spiMerchantId,
        public ?string $paypalMerchantId,
    ) {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.subscription.changed.v1';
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
            'features' => $this->features,
            'max_users' => $this->maxUsers,
            'max_products' => $this->maxProducts,
            'stripe_account_id' => $this->stripeAccountId,
            'spi_merchant_id' => $this->spiMerchantId,
            'paypal_merchant_id' => $this->paypalMerchantId,
        ];
    }
}
