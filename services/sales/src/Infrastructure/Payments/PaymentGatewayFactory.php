<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure\Payments;

use Gnango\Sales\Application\Payments\PaymentGateway;

final class PaymentGatewayFactory
{
    /** The sandbox only where `PAYMENTS_SANDBOX` says so (dev): it confirms payments without money. */
    public static function create(bool $sandbox, SandboxPaymentGateway $sandboxGateway, RoutingGateway $real): PaymentGateway
    {
        return $sandbox ? $sandboxGateway : $real;
    }
}
