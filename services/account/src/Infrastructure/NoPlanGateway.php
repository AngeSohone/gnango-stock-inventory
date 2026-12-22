<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\PlanPaymentGateway;
use Gnango\Account\Domain\PaymentMethod;
use Gnango\Account\Domain\SubscriptionPayment;

/** No provider configured: the owner is told to contact Gnango, and an administrator records the payment. */
final readonly class NoPlanGateway implements PlanPaymentGateway
{
    public function available(PaymentMethod $method): bool
    {
        return false;
    }

    public function start(SubscriptionPayment $payment, string $shopName): array
    {
        throw new \LogicException('no payment provider configured');
    }
}
