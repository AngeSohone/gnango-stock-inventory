<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\SubscriptionStatus;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** A platform administrator sets a shop's plan, period and payout accounts; account.subscription.changed.v1 tells catalog, sales and the others. */
final readonly class ChangeSubscription
{
    public function __construct(private ShopRepository $shops, private EventBus $events, private UnitOfWork $unitOfWork)
    {
    }

    public function __invoke(Actor $actor, string $shopId, Plan $plan, SubscriptionStatus $status, ?\DateTimeImmutable $endsAt, ?string $stripeAccountId, ?string $spiMerchantId, ?string $paypalMerchantId): Shop
    {
        $actor->require(Permission::SHOPS_MANAGE);

        // platform-level: the administrator has no shop scope
        return $this->unitOfWork->system(function () use ($shopId, $plan, $status, $endsAt, $stripeAccountId, $spiMerchantId, $paypalMerchantId): Shop {
            $shop = $this->shops->get($shopId, lock: true) ?? throw new NotFound('shop not found');
            $shop->changeSubscription($plan, $status, $endsAt, $stripeAccountId, $spiMerchantId, $paypalMerchantId);
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());

            return $shop;
        });
    }
}
