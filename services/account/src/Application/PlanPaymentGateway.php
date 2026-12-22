<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\PaymentMethod;
use Gnango\Account\Domain\SubscriptionPayment;

/** Where an owner pays Gnango for the plan online (SPI in the UEMOA, Stripe elsewhere). */
interface PlanPaymentGateway
{
    public function available(PaymentMethod $method): bool;

    /** @return array{provider_ref: string, checkout_url: string} */
    public function start(SubscriptionPayment $payment, string $shopName): array;
}
