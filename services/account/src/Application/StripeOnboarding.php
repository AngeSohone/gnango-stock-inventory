<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

/** Stripe Connect: Gnango creates the shop's Express account, the owner finishes Stripe's form (identity, IBAN). */
interface StripeOnboarding
{
    public function createAccount(string $shopId, string $country, ?string $email, string $name): string;

    public function onboardingLink(string $accountId, string $returnUrl, string $refreshUrl): string;

    /** The owner submitted the form and the account can take card payments. */
    public function isReady(string $accountId): bool;
}
