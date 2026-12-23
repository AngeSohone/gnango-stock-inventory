<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\LongLivedToken;
use Gnango\Marketing\Application\SocialLogin;
use Gnango\Marketing\Application\SocialLoginFailed;
use Gnango\Marketing\Application\SocialOption;
use Gnango\Marketing\Application\SocialSession;

/** Dev only: the network's consent screen is skipped; the « signed-in person » administers two fake accounts. Nothing leaves the machine. */
final readonly class SandboxSocialLogin implements SocialLogin
{
    public function __construct(private string $provider)
    {
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return $redirectUri.'?'.http_build_query(['code' => 'sandbox', 'state' => $state]);
    }

    public function share(string $grant, string $accountId): string
    {
        return $this->provider === 'tiktok' ? self::SHARE_NOT_NEEDED : self::SHARED;
    }

    public function longLivedToken(string $grant, \DateTimeImmutable $now): ?LongLivedToken
    {
        return in_array($this->provider, ['tiktok', 'meta_pages'], true) ? null : new LongLivedToken('sandbox-long-lived-token-0000', $now->modify('+60 days'));
    }

    public function accounts(string $code, string $redirectUri): SocialSession
    {
        if ($code !== 'sandbox') {
            throw new SocialLoginFailed('unknown sandbox code');
        }
        if ($this->provider === 'meta_pages') {
            $pages = ['page-1' => ['t' => 'sandbox-page-token', 'n' => 'Awa Wax (sandbox)', 'ig' => 'ig-1', 'in' => 'awa_wax']];

            return new SocialSession([new SocialOption('page-1', 'Awa Wax (sandbox)', 'Instagram @awa_wax', ['facebook'])], json_encode($pages, \JSON_THROW_ON_ERROR));
        }
        if ($this->provider === 'tiktok') {
            return new SocialSession([
                new SocialOption('7495-awa_ci', 'Awa Wax (sandbox)', 'TikTok Shop · CI', ['tiktok']),
                new SocialOption('7496-awa_sn', 'Awa Wax Dakar (sandbox)', 'TikTok Shop · SN', ['tiktok']),
            ]);
        }

        return new SocialSession([
            new SocialOption('1234567890', 'Awa Wax catalogue (sandbox)', 'Business: Awa Wax', MetaLogin::CHANNELS),
            new SocialOption('2234567890', 'Awa Boutique catalogue (sandbox)', 'Business: Awa Wax', MetaLogin::CHANNELS),
        ], 'sandbox');
    }
}
