<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\Slug;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Identity;

/**
 * An administrator opens a shop (its owner joins by invitation), or, when self-service is on, anyone with a verified
 * email opens their own and becomes its owner.
 */
final readonly class CreateShop
{
    public function __construct(
        private ShopRepository $shops,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
        private bool $selfService = false,
        private ?PlanCatalogue $plans = null,
    ) {
    }

    /** @param list<mixed> $productTypes */
    public function __invoke(Identity $who, string $name, string $country, ?string $currency = null, array $productTypes = [], ?string $slug = null): Shop
    {
        if (!$who->isAdmin && !$this->selfService) {
            throw new PermissionDenied('shops are opened by Gnango: ask for an invitation');
        }
        if (!$who->isAdmin && ($who->email === null || !$who->emailVerified)) {
            throw new PermissionDenied('your account has no verified email');
        }

        // the shop does not exist yet, so no shop scope: a platform-level transaction; the shop and its events commit together
        return $this->unitOfWork->system(function () use ($who, $name, $country, $currency, $productTypes, $slug): Shop {
            $address = $slug !== null && $slug !== '' ? $this->free(Slug::check($slug)) : Slug::firstFree($name, fn (string $candidate): bool => $this->shops->slugTaken($candidate));
            $shop = Shop::open($name, $country, $currency, $address, $this->clock->now(), $productTypes, $who->isAdmin ? null : $who->userId, $who->email, $this->plans?->spec(Plan::STARTER));
            $this->shops->add($shop);
            $this->events->publish($shop->pullEvents());

            return $shop;
        });
    }

    private function free(string $slug): string
    {
        if ($this->shops->slugTaken($slug)) {
            throw new AlreadyExists('this address is already taken', 'SLUG_TAKEN');
        }

        return $slug;
    }
}
