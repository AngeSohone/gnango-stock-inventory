<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\ProfilePatch;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\Slug;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** The owner edits the profile (VAT, delivery, payments to the owner, address…): `If-Match` guards against a stale form. */
final readonly class UpdateShop
{
    public function __construct(private ShopRepository $shops, private EventBus $events, private UnitOfWork $unitOfWork)
    {
    }

    public function __invoke(Actor $actor, int $expectedVersion, ProfilePatch $patch): Shop
    {
        $actor->require(Permission::SHOP_WRITE);
        $shopId = $actor->shop();
        $slug = $patch->slug === null ? null : Slug::check($patch->slug);
        if ($slug !== null) {
            // the address is unique across shops: ask as the system (a shop only sees itself), then work as the shop
            $taken = $this->unitOfWork->system(fn (): bool => $this->shops->slugTaken($slug, $shopId));
            if ($taken) {
                throw new AlreadyExists('this address is already taken', 'SLUG_TAKEN');
            }
        }

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $expectedVersion, $patch): Shop {
            $shop = $this->shops->get($shopId, lock: true) ?? throw new NotFound('shop not found');
            if ($shop->version() !== $expectedVersion) {
                throw new VersionConflict("the shop was modified (current version {$shop->version()})");
            }
            $shop->updateProfile($patch);
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());

            return $shop;
        });
    }
}
