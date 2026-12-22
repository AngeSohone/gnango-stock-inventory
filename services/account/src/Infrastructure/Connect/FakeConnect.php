<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Connect;

use Gnango\Account\Application\PayPalOnboarding;
use Gnango\Account\Application\StripeOnboarding;

/** Test environment: Stripe and PayPal answer from memory, and the test decides what they say. */
final class FakeConnect implements StripeOnboarding, PayPalOnboarding
{
    public bool $stripeReady = false;
    public ?string $paypalMerchant = null;
    public bool $paypalReady = false;
    /** @var list<string> */
    public array $calls = [];

    public function createAccount(string $shopId, string $country, ?string $email, string $name): string
    {
        $this->calls[] = "stripe.create:{$country}:".($email ?? '');

        return 'acct_1Fake'.substr(md5($shopId), 0, 10);
    }

    public function onboardingLink(string $accountId, string $returnUrl, string $refreshUrl): string
    {
        $this->calls[] = 'stripe.link:'.$accountId;

        return 'https://connect.stripe.test/setup/'.$accountId;
    }

    public function isReady(string $accountId): bool
    {
        return $this->stripeReady;
    }

    public function signupLink(string $shopId, string $returnUrl): string
    {
        $this->calls[] = 'paypal.link:'.$shopId;

        return 'https://paypal.test/signup?return='.rawurlencode($returnUrl);
    }

    public function status(string $shopId): array
    {
        return [$this->paypalMerchant, $this->paypalReady];
    }
}
