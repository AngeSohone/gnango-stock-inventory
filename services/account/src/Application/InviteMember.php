<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Invitation;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Kernel\Security\Role;

/** The owner invites someone by email: a link valid for a few days, counted against the plan's number of users. */
final readonly class InviteMember
{
    public function __construct(
        private ShopRepository $shops,
        private InvitationRepository $invitations,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
        private int $ttlDays = 7,
    ) {
    }

    public function __invoke(Actor $actor, string $email, Role $role): Invitation
    {
        $actor->require(Permission::MEMBERS_MANAGE);

        return $this->unitOfWork->transactional($actor->shop(), function () use ($actor, $email, $role): Invitation {
            $shop = $this->shops->get($actor->shop(), lock: true) ?? throw new NotFound('shop not found');
            $shop->checkRoomForOneMore($shop->activeMembers() + count($this->invitations->pendingForShop($shop->id)));
            $invitation = Invitation::create($shop, $email, $role, $actor->userId, $this->clock->now(), $this->ttlDays);
            $this->invitations->add($invitation);
            $this->events->publish($invitation->pullEvents());

            return $invitation;
        });
    }

    public function ttlDays(): int
    {
        return $this->ttlDays;
    }
}
