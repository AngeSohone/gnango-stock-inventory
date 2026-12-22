<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\Versioned;
use Gnango\Kernel\Money\Money;

/** A subscription payment was received (recorded by an administrator, or confirmed by the provider). */
final readonly class SubscriptionPaid extends ShopEvent implements Versioned
{
    public function __construct(string $shopId, public string $paymentId, public int $version, public Plan $plan, public int $months, public Money $amount, public PaymentMethod $method)
    {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.subscription.paid.v1';
    }

    public function subject(): string
    {
        return $this->paymentId;
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return ['shop_id' => $this->shopId, 'payment_id' => $this->paymentId, 'plan' => $this->plan->value, 'months' => $this->months, 'amount_minor' => $this->amount->amount, 'currency' => $this->amount->currency->value, 'method' => $this->method->value];
    }
}
