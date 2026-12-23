<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\LongLivedToken;
use Gnango\Marketing\Application\SocialLogin;
use Gnango\Marketing\Application\SocialLoginFailed;
use Gnango\Marketing\Application\SocialOption;
use Gnango\Marketing\Application\SocialSession;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Facebook Login: the catalogues of the businesses the person is a member of. Needs a Meta app with Facebook Login and the
 * permissions `catalog_management` and `business_management` (app review), and `{WEB_APP_URL}/connect/callback` listed as a valid
 * OAuth redirect URI.
 */
class MetaLogin implements SocialLogin
{
    /** a Meta catalogue feeds both the Facebook/Instagram shop and the WhatsApp Business catalogue */
    public const CHANNELS = ['facebook', 'whatsapp'];
    public const SCOPES = 'catalog_management,business_management';

    public function __construct(protected HttpClientInterface $client, protected string $appId, protected string $appSecret, protected string $version, protected ?string $businessId = null)
    {
    }

    /** Facebook's token exchange: a short sign-in token, or a long one still valid (renewal), becomes a token that lasts about 60 days. Never throws: a refusal is null. */
    public function longLivedToken(string $grant, \DateTimeImmutable $now): ?LongLivedToken
    {
        if ($grant === '') {
            return null;
        }
        try {
            $answer = $this->get('oauth/access_token', ['grant_type' => 'fb_exchange_token', 'client_id' => $this->appId, 'client_secret' => $this->appSecret, 'fb_exchange_token' => $grant]);
            $token = $answer['access_token'] ?? null;
            if (!is_string($token)) {
                return null;
            }
            $seconds = (int) ($answer['expires_in'] ?? 0) ?: 60 * 86400;

            return new LongLivedToken($token, $now->modify("+{$seconds} seconds"));
        } catch (SocialLoginFailed) {
            return null;
        }
    }

    /** Add Gnango's Business Manager as a partner of the catalogue, with the owner's own token. Any refusal leaves the manual step to the owner. */
    public function share(string $grant, string $accountId): string
    {
        if ($this->businessId === null || $this->businessId === '' || $grant === '') {
            return self::SHARE_MANUAL;
        }
        try {
            $response = $this->client->request('POST', "https://graph.facebook.com/{$this->version}/{$accountId}/agencies", ['body' => ['business' => $this->businessId, 'permitted_tasks' => '["MANAGE"]', 'access_token' => $grant], 'timeout' => 15]);

            return $response->getStatusCode() >= 400 ? self::SHARE_MANUAL : self::SHARED;
        } catch (ExceptionInterface) {
            return self::SHARE_MANUAL;
        }
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return "https://www.facebook.com/{$this->version}/dialog/oauth?".http_build_query(['client_id' => $this->appId, 'redirect_uri' => $redirectUri, 'state' => $state, 'response_type' => 'code', 'scope' => static::SCOPES]);
    }

    public function accounts(string $code, string $redirectUri): SocialSession
    {
        $token = $this->get('oauth/access_token', ['client_id' => $this->appId, 'client_secret' => $this->appSecret, 'redirect_uri' => $redirectUri, 'code' => $code])['access_token'] ?? null;
        if (!is_string($token)) {
            throw new SocialLoginFailed('unexpected answer from Facebook');
        }
        $options = [];
        $businesses = $this->get('me/businesses', ['fields' => 'id,name', 'access_token' => $token]);
        foreach (is_array($businesses['data'] ?? null) ? $businesses['data'] : [] as $business) {
            foreach (['owned_product_catalogs', 'client_product_catalogs'] as $edge) {
                $found = $this->get("{$business['id']}/{$edge}", ['fields' => 'id,name', 'access_token' => $token]);
                foreach (is_array($found['data'] ?? null) ? $found['data'] : [] as $catalog) {
                    $id = (string) $catalog['id'];
                    $options[$id] ??= new SocialOption($id, (string) ($catalog['name'] ?? $id), 'Business: '.($business['name'] ?? $business['id']), self::CHANNELS);
                }
            }
        }

        return new SocialSession(array_values($options), $token);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     *
     * @throws SocialLoginFailed
     */
    protected function get(string $path, array $params): array
    {
        try {
            $response = $this->client->request('GET', "https://graph.facebook.com/{$this->version}/{$path}", ['query' => $params, 'timeout' => 15]);
            $status = $response->getStatusCode();
            $body = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface) {
            throw new SocialLoginFailed('Facebook could not be reached');
        }
        $body = is_array($body) ? $body : [];
        if ($status >= 400) {
            throw new SocialLoginFailed(is_array($body['error'] ?? null) && is_string($body['error']['message'] ?? null) ? mb_substr($body['error']['message'], 0, 200) : "HTTP {$status}");
        }

        return $body;
    }
}
