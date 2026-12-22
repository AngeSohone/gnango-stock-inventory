<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

/** What the PayPal webhook handler needs from PayPal. */
interface PayPalApi
{
    /**
     * Takes the money the customer approved.
     *
     * @return array<string, mixed> PayPal's order (status COMPLETED when it worked), empty when refused
     */
    public function capture(string $paypalOrderId, string $merchantId): array;

    /**
     * PayPal checks its own signature (the certificate is theirs).
     *
     * @param array<string, string> $headers lower-case names
     * @param array<string, mixed>  $event
     */
    public function verifyWebhook(array $headers, array $event): bool;
}
