<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/**
 * Sign in with a network (Facebook / TikTok) to prove which catalogue or shop belongs to the person. No user token is ever
 * kept or returned: only the ids they administer leave this port.
 */
interface SocialLogin
{
    public const SHARED = 'done'; // Gnango's business can now publish into the account
    public const SHARE_MANUAL = 'manual'; // not possible automatically: the owner must share it
    public const SHARE_NOT_NEEDED = 'not_needed'; // the network's authorisation already covers publishing

    public function authorizeUrl(string $state, string $redirectUri): string;

    /** @throws SocialLoginFailed */
    public function accounts(string $code, string $redirectUri): SocialSession;

    /**
     * Exchange the sign-in token (or a still-valid long-lived one, to renew it) for a long-lived token that publishes for
     * this shop. null when the network keeps no token or refuses.
     */
    public function longLivedToken(string $grant, \DateTimeImmutable $now): ?LongLivedToken;

    /** Let Gnango's business publish into the chosen account (SHARED, SHARE_MANUAL or SHARE_NOT_NEEDED). Never throws: a refusal is SHARE_MANUAL. */
    public function share(string $grant, string $accountId): string;
}
