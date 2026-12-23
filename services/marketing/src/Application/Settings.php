<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/** What the platform configures for marketing (environment variables). */
final readonly class Settings
{
    public function __construct(
        public string $storefrontUrl,
        public string $webAppUrl,
        public string $metaGraphVersion,
        public string $metaAppId,
        public string $metaAppSecret,
        public string $metaBusinessId,
        public string $tiktokAppKey,
        public string $tiktokAppSecret,
        public string $tiktokServiceId,
        public int $tiktokWeightGrams = 500,
        public int $tiktokLengthCm = 20,
        public int $tiktokWidthCm = 15,
        public int $tiktokHeightCm = 10,
    ) {
    }

    /** Where networks send the owner back after signing in: the web app. */
    public function redirectUri(): string
    {
        return rtrim($this->webAppUrl, '/').'/connect/callback';
    }
}
