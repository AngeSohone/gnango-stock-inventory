<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\LongLivedToken;
use Gnango\Marketing\Application\SocialLoginFailed;
use Gnango\Marketing\Application\SocialOption;
use Gnango\Marketing\Application\SocialSession;

/**
 * Facebook Login for the owner's own Page and Instagram account: post and answer comments. Needs the permissions `pages_show_list`,
 * `pages_read_engagement`, `pages_manage_posts`, `pages_manage_engagement`, `instagram_basic`, `instagram_content_publish`,
 * `instagram_manage_comments` (app review). The Page tokens read here come from a long-lived user token, so they do not expire.
 */
final class MetaPagesLogin extends MetaLogin
{
    public const SCOPES = 'pages_show_list,pages_read_engagement,pages_manage_posts,pages_manage_engagement,instagram_basic,instagram_content_publish,instagram_manage_comments';

    public function share(string $grant, string $accountId): string
    {
        return self::SHARE_NOT_NEEDED;
    }

    public function longLivedToken(string $grant, \DateTimeImmutable $now): ?LongLivedToken
    {
        return null;
    }

    public function accounts(string $code, string $redirectUri): SocialSession
    {
        $short = $this->get('oauth/access_token', ['client_id' => $this->appId, 'client_secret' => $this->appSecret, 'redirect_uri' => $redirectUri, 'code' => $code])['access_token'] ?? null;
        if (!is_string($short)) {
            throw new SocialLoginFailed('unexpected answer from Facebook');
        }
        $long = $this->get('oauth/access_token', ['grant_type' => 'fb_exchange_token', 'client_id' => $this->appId, 'client_secret' => $this->appSecret, 'fb_exchange_token' => $short])['access_token'] ?? null;
        if (!is_string($long)) {
            throw new SocialLoginFailed('unexpected answer from Facebook');
        }
        $found = $this->get('me/accounts', ['access_token' => $long, 'limit' => 50, 'fields' => 'id,name,access_token,instagram_business_account{id,username}']);
        $options = [];
        $pages = [];
        foreach (is_array($found['data'] ?? null) ? $found['data'] : [] as $page) {
            if (!is_string($page['access_token'] ?? null) || $page['access_token'] === '') {
                continue;
            }
            $ig = is_array($page['instagram_business_account'] ?? null) ? $page['instagram_business_account'] : [];
            $id = (string) $page['id'];
            $options[] = new SocialOption($id, (string) ($page['name'] ?? $id), isset($ig['username']) ? 'Instagram @'.$ig['username'] : 'Facebook uniquement', ['facebook']);
            $pages[$id] = ['t' => $page['access_token'], 'n' => $page['name'] ?? '', 'ig' => $ig['id'] ?? '', 'in' => $ig['username'] ?? ''];
        }

        return new SocialSession($options, json_encode((object) $pages, \JSON_THROW_ON_ERROR));
    }
}
