<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

/** PayPal for Partners: the owner connects their own business account in a few clicks. */
interface PayPalOnboarding
{
    /** PayPal's sign-up page; PayPal sends the owner back to `$returnUrl`. */
    public function signupLink(string $shopId, string $returnUrl): string;

    /** @return array{?string, bool} the shop's merchant id (found from the tracking id) and whether it can receive payments */
    public function status(string $shopId): array;
}
