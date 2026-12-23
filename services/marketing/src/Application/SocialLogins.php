<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/** The sign-in of each provider (meta, tiktok, meta_pages), null when the platform has none configured. */
final readonly class SocialLogins
{
    public const PROVIDERS = ['meta', 'tiktok', 'meta_pages'];

    /** @param array<string, ?SocialLogin> $byProvider */
    public function __construct(private array $byProvider)
    {
    }

    public function get(string $provider): ?SocialLogin
    {
        return $this->byProvider[$provider] ?? null;
    }
}
