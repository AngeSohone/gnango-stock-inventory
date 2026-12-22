<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\PlanPaymentGateway;
use Gnango\Account\Domain\PaymentMethod;
use Gnango\Account\Domain\SubscriptionPayment;

/** Development only: the checkout is a page of the web app where the owner plays the provider and picks "paid" or "failed". */
final readonly class SandboxPlanGateway implements PlanPaymentGateway
{
    public function __construct(private string $webAppUrl, private bool $enabled = false)
    {
    }

    public function available(PaymentMethod $method): bool
    {
        return $this->enabled && $method->online();
    }

    public function start(SubscriptionPayment $payment, string $shopName): array
    {
        return ['provider_ref' => 'sandbox_'.substr(str_replace('-', '', $payment->id), 0, 20), 'checkout_url' => rtrim($this->webAppUrl, '/').'/billing/sandbox/'.$payment->id];
    }
}
