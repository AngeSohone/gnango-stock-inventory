<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Messaging\PeriodicJob;
use Gnango\Kernel\Persistence\UnitOfWork;

/**
 * Periodic job: tokens from owners' sign-ins last about 60 days. Those ending within ten days are exchanged again while still
 * valid; one that cannot be renewed simply expires and the owner reconnects.
 */
final readonly class RenewMetaTokens implements PeriodicJob
{
    public const WINDOW = '+10 days';

    public function __construct(private UnitOfWork $unitOfWork, private ShopRepository $shops, private SecretBox $secrets, private SocialLogins $logins, private Clock $clock)
    {
    }

    public function intervalSeconds(): int
    {
        return 6 * 3600;
    }

    public function __invoke(): int
    {
        $login = $this->logins->get('meta');
        if ($login === null) {
            return 0;
        }
        $now = $this->clock->now();
        $due = $this->unitOfWork->system(fn (): array => $this->shops->expiringMetaTokens($now->modify(self::WINDOW)));
        $renewed = 0;
        foreach ($due as $shopId) {
            $renewed += $this->unitOfWork->transactional($shopId, function () use ($shopId, $login, $now): int {
                $shop = $this->shops->lock($shopId);
                $current = $shop->metaTokenSealed !== null ? $this->secrets->open($shop->metaTokenSealed) : null;
                if ($current === null || $current === '' || !$shop->metaTokenUsable($now)) {
                    return 0; // unreadable or already expired: the owner has to reconnect
                }
                $fresh = $login->longLivedToken($current, $now);
                if ($fresh === null) {
                    return 0;
                }
                $shop->setMetaToken($this->secrets->seal($fresh->token), '…'.substr($fresh->token, -4), $fresh->expiresAt);
                $this->shops->save($shop);

                return 1;
            });
        }

        return $renewed;
    }
}
