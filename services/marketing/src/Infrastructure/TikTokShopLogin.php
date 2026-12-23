<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Clock\Clock;
use Gnango\Marketing\Application\LongLivedToken;
use Gnango\Marketing\Application\SocialLogin;
use Gnango\Marketing\Application\SocialLoginFailed;
use Gnango\Marketing\Application\SocialOption;
use Gnango\Marketing\Application\SocialSession;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * TikTok Shop seller authorisation: the shops the seller authorised for Gnango's TikTok Shop app. Needs a TikTok Shop Partner app
 * (`app_key`, `app_secret`, `service_id`) whose redirect URL is `{WEB_APP_URL}/connect/callback`.
 */
final readonly class TikTokShopLogin implements SocialLogin
{
    public function __construct(
        private HttpClientInterface $client,
        private Clock $clock,
        private string $appKey,
        private string $appSecret,
        private string $serviceId,
        private string $authUrl = 'https://auth.tiktok-shops.com',
        private string $apiUrl = 'https://open-api.tiktokglobalshop.com',
        private string $authorizeUrl = 'https://services.tiktokshop.com',
    ) {
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        // the redirect URL is the one registered in TikTok Shop Partner Center, not a request parameter
        return "{$this->authorizeUrl}/open/authorize?".http_build_query(['service_id' => $this->serviceId, 'state' => $state]);
    }

    /**
     * The seller's tokens, kept sealed to publish for the shop. Given a bundle whose access token is about to end, the refresh
     * token gets a new one. null when TikTok refuses (the owner reconnects).
     */
    public function longLivedToken(string $grant, \DateTimeImmutable $now): ?LongLivedToken
    {
        $current = json_decode($grant, true);
        if (!is_array($current)) {
            return null;
        }
        if ((float) ($current['ae'] ?? 0) > $now->getTimestamp() + 3 * 86400) { // just issued: nothing to refresh
            return new LongLivedToken($grant, (new \DateTimeImmutable())->setTimestamp((int) $current['ae']));
        }
        try {
            $response = $this->client->request('GET', "{$this->authUrl}/api/v2/token/refresh", ['query' => ['app_key' => $this->appKey, 'app_secret' => $this->appSecret, 'refresh_token' => $current['r'] ?? '', 'grant_type' => 'refresh_token'], 'timeout' => 15]);
            $status = $response->getStatusCode();
            $body = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface) {
            return null;
        }
        if ($status >= 400 || !is_array($body) || !in_array($body['code'] ?? null, [0, null], true) || !is_array($body['data'] ?? null) || !isset($body['data']['access_token'])) {
            return null;
        }
        $fresh = self::bundle($body['data']);

        return new LongLivedToken($fresh, (new \DateTimeImmutable())->setTimestamp((int) ($body['data']['access_token_expire_in'] ?? 0)));
    }

    public function share(string $grant, string $accountId): string
    {
        return self::SHARE_NOT_NEEDED; // the seller's authorisation of Gnango's app already covers publishing
    }

    public function accounts(string $code, string $redirectUri): SocialSession
    {
        [$status, $body] = $this->read('GET', "{$this->authUrl}/api/v2/token/get", ['query' => ['app_key' => $this->appKey, 'app_secret' => $this->appSecret, 'auth_code' => $code, 'grant_type' => 'authorized_code']]);
        if ($status >= 400 || !in_array($body['code'] ?? null, [0, null], true)) {
            throw new SocialLoginFailed(mb_substr((string) ($body['message'] ?? "HTTP {$status}"), 0, 200));
        }
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        if (!is_string($data['access_token'] ?? null)) {
            throw new SocialLoginFailed('unexpected answer from TikTok');
        }
        $path = '/authorization/202309/shops';
        $params = ['app_key' => $this->appKey, 'timestamp' => (string) $this->clock->now()->getTimestamp()];
        $params['sign'] = TikTokSigner::sign($this->appSecret, $path, $params);
        [$shopsStatus, $answer] = $this->read('GET', $this->apiUrl.$path, ['query' => $params, 'headers' => ['x-tts-access-token' => $data['access_token']]]);
        if ($shopsStatus >= 400 || !in_array($answer['code'] ?? null, [0, null], true)) {
            throw new SocialLoginFailed(mb_substr((string) ($answer['message'] ?? "HTTP {$shopsStatus}"), 0, 200));
        }
        $options = [];
        foreach (is_array($answer['data']['shops'] ?? null) ? $answer['data']['shops'] : [] as $shop) {
            $id = (string) $shop['id'];
            $options[] = new SocialOption($id, (string) (($shop['name'] ?? '') ?: $id), trim('TikTok Shop · '.($shop['region'] ?? ''), ' ·'), ['tiktok']);
        }

        return new SocialSession($options, self::bundle($data));
    }

    /** The seller's access and refresh tokens (and when they end, unix seconds), as one sealed value.
     *
     * @param array<mixed> $data
     */
    public static function bundle(array $data): string
    {
        return json_encode(['a' => $data['access_token'] ?? '', 'r' => $data['refresh_token'] ?? '', 'ae' => $data['access_token_expire_in'] ?? 0, 're' => $data['refresh_token_expire_in'] ?? 0], \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, array<mixed>}
     */
    private function read(string $method, string $url, array $options): array
    {
        try {
            $response = $this->client->request($method, $url, $options + ['timeout' => 15]);
            $status = $response->getStatusCode();
            $body = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface) {
            throw new SocialLoginFailed('TikTok could not be reached');
        }

        return [$status, is_array($body) ? $body : []];
    }
}
