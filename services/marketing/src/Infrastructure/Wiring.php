<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Clock\Clock;
use Gnango\Marketing\Application\PageClient;
use Gnango\Marketing\Application\Publishers;
use Gnango\Marketing\Application\Sealer;
use Gnango\Marketing\Application\SecretBox;
use Gnango\Marketing\Application\Settings;
use Gnango\Marketing\Application\Signer;
use Gnango\Marketing\Application\SocialLogins;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Which adapter serves each channel and sign-in, from the environment: the sandbox in development (nothing leaves Gnango), the
 * real networks otherwise. A network whose credentials are missing is simply not offered.
 */
final class Wiring
{
    public const DEV_STATE_KEY = 'gnango-dev-state-key-not-a-secret';

    public static function secretBox(string $keys, string $environment): SecretBox
    {
        return SecretBoxFactory::create($keys, $environment);
    }

    public static function stateKey(string $key, string $environment): string
    {
        if ($key === '') {
            if ($environment === 'prod') {
                throw new \RuntimeException('SOCIAL_STATE_KEY is required in production: a long random secret');
            }

            return self::DEV_STATE_KEY;
        }
        if ($environment === 'prod' && $key === self::DEV_STATE_KEY) {
            throw new \RuntimeException('the development state key is refused in production');
        }

        return $key;
    }

    public static function signer(string $key, string $environment, Clock $clock): Signer
    {
        return new HmacSigner(self::stateKey($key, $environment), $clock);
    }

    public static function sealer(string $key, string $environment, Clock $clock): Sealer
    {
        return new SodiumSealer(self::stateKey($key, $environment), $clock);
    }

    public static function publishers(bool $sandbox, string $environment, SecretBox $secrets, HttpClientInterface $http, Clock $clock, Settings $settings, SandboxPublisher $fake): Publishers
    {
        self::refuseSandboxInProduction($sandbox, $environment);
        if ($sandbox) {
            return new Publishers(['facebook' => $fake, 'whatsapp' => $fake, 'tiktok' => $fake]);
        }
        $meta = new MetaCatalogPublisher($secrets, $http, $clock, $settings->metaGraphVersion);
        $tiktok = $settings->tiktokAppKey !== '' && $settings->tiktokAppSecret !== ''
            ? new TikTokPublisher($http, $clock, $secrets, $settings->tiktokAppKey, $settings->tiktokAppSecret, weightGrams: $settings->tiktokWeightGrams, lengthCm: $settings->tiktokLengthCm, widthCm: $settings->tiktokWidthCm, heightCm: $settings->tiktokHeightCm)
            : null;

        return new Publishers(['facebook' => $meta, 'whatsapp' => $meta, 'tiktok' => $tiktok]);
    }

    public static function logins(bool $sandbox, string $environment, HttpClientInterface $http, Clock $clock, Settings $settings): SocialLogins
    {
        self::refuseSandboxInProduction($sandbox, $environment);
        if ($sandbox) {
            return new SocialLogins(['meta' => new SandboxSocialLogin('meta'), 'tiktok' => new SandboxSocialLogin('tiktok'), 'meta_pages' => new SandboxSocialLogin('meta_pages')]);
        }
        $meta = $settings->metaAppId !== '' && $settings->metaAppSecret !== '';
        $business = $settings->metaBusinessId !== '' ? $settings->metaBusinessId : null;

        return new SocialLogins([
            'meta' => $meta ? new MetaLogin($http, $settings->metaAppId, $settings->metaAppSecret, $settings->metaGraphVersion, $business) : null,
            'meta_pages' => $meta ? new MetaPagesLogin($http, $settings->metaAppId, $settings->metaAppSecret, $settings->metaGraphVersion) : null,
            'tiktok' => $settings->tiktokAppKey !== '' && $settings->tiktokAppSecret !== '' && $settings->tiktokServiceId !== ''
                ? new TikTokShopLogin($http, $clock, $settings->tiktokAppKey, $settings->tiktokAppSecret, $settings->tiktokServiceId)
                : null,
        ]);
    }

    public static function pageClient(bool $sandbox, string $environment, HttpClientInterface $http, Clock $clock, Settings $settings, SandboxPageClient $fake): PageClient
    {
        self::refuseSandboxInProduction($sandbox, $environment);

        return $sandbox ? $fake : new MetaPageClient($http, $clock, $settings->metaGraphVersion);
    }

    private static function refuseSandboxInProduction(bool $sandbox, string $environment): void
    {
        if ($sandbox && $environment === 'prod') {
            throw new \RuntimeException('SOCIAL_SANDBOX is refused in production: nothing would really be published');
        }
    }
}
