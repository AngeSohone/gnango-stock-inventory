<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;

final class Shop extends AggregateRoot
{
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly Currency $currency,
        public readonly \DateTimeImmutable $createdAt,
        private Plan $plan,
        private SubscriptionStatus $status,
        private ?\DateTimeImmutable $endsAt,
        private int $subscriptionVersion,
        private ?string $stripeAccountId,
        private ?string $spiMerchantId,
        private ?string $paypalMerchantId,
    ) {
    }

    /** A new shop starts on the free demo for 30 days; the other services learn its plan right away. */
    public static function create(string $name, string $currency, \DateTimeImmutable $now): self
    {
        $name = trim($name);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            throw new InvalidValue('the shop name has 2 to 120 characters', 'name');
        }
        $parsed = Currency::tryFrom($currency);
        if ($parsed === null) {
            throw new InvalidValue('currency must be XOF, EUR or USD', 'currency');
        }
        $shop = new self(Ids::new(), $name, $parsed, $now, Plan::STARTER, SubscriptionStatus::TRIAL, $now->modify('+'.Plan::TRIAL_DAYS.' days'), 1, null, null, null);
        $shop->record(new ShopCreated($shop->id, $shop->name, $parsed->value));
        $shop->recordSubscription();

        return $shop;
    }

    /** Rebuilds a stored shop: no validation (it was valid when saved) and no event. */
    public static function restore(
        string $id,
        string $name,
        string $currency,
        \DateTimeImmutable $createdAt,
        Plan $plan = Plan::STARTER,
        SubscriptionStatus $status = SubscriptionStatus::TRIAL,
        ?\DateTimeImmutable $endsAt = null,
        int $subscriptionVersion = 0,
        ?string $stripeAccountId = null,
        ?string $spiMerchantId = null,
        ?string $paypalMerchantId = null,
    ): self {
        return new self($id, $name, Currency::from($currency), $createdAt, $plan, $status, $endsAt, $subscriptionVersion, $stripeAccountId, $spiMerchantId, $paypalMerchantId);
    }

    /**
     * An administrator sets the plan, the period and where the shop is paid (accounts they checked). The same call
     * again re-sends the state to the other services.
     */
    public function changeSubscription(Plan $plan, SubscriptionStatus $status, ?\DateTimeImmutable $endsAt, ?string $stripeAccountId, ?string $spiMerchantId, ?string $paypalMerchantId): void
    {
        [$this->plan, $this->status, $this->endsAt] = [$plan, $status, $endsAt];
        $this->stripeAccountId = self::account($stripeAccountId, 'stripe_account_id');
        $this->spiMerchantId = self::account($spiMerchantId, 'spi_merchant_id');
        $this->paypalMerchantId = self::account($paypalMerchantId, 'paypal_merchant_id');
        ++$this->subscriptionVersion;
        $this->recordSubscription();
    }

    public function subscriptionVersion(): int
    {
        return $this->subscriptionVersion;
    }

    public function plan(): Plan
    {
        return $this->plan;
    }

    public function status(): SubscriptionStatus
    {
        return $this->status;
    }

    public function endsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function stripeAccountId(): ?string
    {
        return $this->stripeAccountId;
    }

    public function spiMerchantId(): ?string
    {
        return $this->spiMerchantId;
    }

    public function paypalMerchantId(): ?string
    {
        return $this->paypalMerchantId;
    }

    private function recordSubscription(): void
    {
        $this->record(new SubscriptionChanged($this->id, $this->subscriptionVersion, $this->plan, $this->status, $this->endsAt, $this->stripeAccountId, $this->spiMerchantId, $this->paypalMerchantId));
    }

    /** Identifiers, never secrets: a short token. */
    private static function account(?string $value, string $field): ?string
    {
        $value = $value === null ? null : trim($value);
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_.@:-]{1,100}$/', $value) !== 1) {
            throw new InvalidValue('an account identifier has 1 to 100 letters, digits or _ . @ : -', $field);
        }

        return $value;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'currency' => $this->currency->value,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'subscription' => [
                'plan' => $this->plan->value,
                'status' => $this->status->value,
                'blocked' => $this->status->blocked(),
                'ends_at' => $this->endsAt?->format(\DATE_ATOM),
                'features' => $this->plan->features(),
                'max_users' => $this->plan->maxUsers(),
                'max_products' => $this->plan->maxProducts(),
                'stripe_account_id' => $this->stripeAccountId,
                'spi_merchant_id' => $this->spiMerchantId,
                'paypal_merchant_id' => $this->paypalMerchantId,
                'version' => $this->subscriptionVersion,
            ],
        ];
    }
}
