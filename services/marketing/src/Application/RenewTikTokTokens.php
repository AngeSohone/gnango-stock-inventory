<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Messaging\PeriodicJob;
use Gnango\Kernel\Persistence\UnitOfWork;

/**
 * Periodic job: a seller's TikTok access token (about 7 days) is refreshed with its refresh token before it ends. One that cannot
 * be renewed simply expires and the owner reconnects.
 */
final readonly class RenewTikTokTokens implements PeriodicJob
{
    public const WINDOW = '+2 days';

    public function __construct(private UnitOfWork $unitOfWork, private ShopRepository $shops, private SecretBox $secrets, private SocialLogins $logins, private Clock $clock)
    {
    }

    public function intervalSeconds(): int
    {
        return 6 * 3600;
    }

    public function __invoke(): int
    {
        $login = $this->logins->get('tiktok');
        if ($login === null) {
            return 0;
        }
        $now = $this->clock->now();
        $due = $this->unitOfWork->system(fn (): array => $this->shops->expiringTiktokTokens($now->modify(self::WINDOW)));
        $renewed = 0;
        foreach ($due as $shopId) {
            $renewed += $this->unitOfWork->transactional($shopId, function () use ($shopId, $login, $now): int {
                $shop = $this->shops->lock($shopId);
                $current = $shop->tiktokTokenSealed !== null ? $this->secrets->open($shop->tiktokTokenSealed) : null;
                if ($current === null || $current === '') {
                    return 0;
                }
                $fresh = $login->longLivedToken($current, $now);
                if ($fresh === null) {
                    return 0;
                }
                $shop->setTiktokToken($this->secrets->seal($fresh->token), $fresh->expiresAt);
                $this->shops->save($shop);

                return 1;
            });
        }

        return $renewed;
    }
}
