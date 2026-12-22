<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Invitation;
use Gnango\Account\Domain\InvitationStatus;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Identity;
use Gnango\Kernel\Security\Permission;
use Gnango\Kernel\Security\Role;

/** Listing, revoking and accepting invitations. */
final readonly class Invitations
{
    public function __construct(
        private ShopRepository $shops,
        private InvitationRepository $invitations,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** @return list<Invitation> */
    public function pending(Actor $actor): array
    {
        $actor->require(Permission::MEMBERS_MANAGE);

        return $this->unitOfWork->transactional($actor->shop(), fn (): array => $this->invitations->pendingForShop($actor->shop()));
    }

    public function revoke(Actor $actor, string $invitationId): void
    {
        $actor->require(Permission::MEMBERS_MANAGE);
        $this->unitOfWork->transactional($actor->shop(), function () use ($actor, $invitationId): void {
            $invitation = $this->invitations->get($invitationId);
            if ($invitation === null || $invitation->shopId !== $actor->shop()) {
                throw new NotFound('invitation not found');
            }
            $invitation->revoke();
            $this->invitations->save($invitation);
        });
    }

    /**
     * The signed-in user joins the shop: their verified email must be the one invited.
     *
     * @return array{0: \Gnango\Account\Domain\Shop, 1: Role}
     */
    public function accept(Identity $who, string $token): array
    {
        $found = $this->unitOfWork->system(fn (): ?Invitation => $this->invitations->byToken($token));
        if ($found === null || $found->status() !== InvitationStatus::PENDING) {
            throw new NotFound('invitation not found or no longer valid');
        }

        return $this->unitOfWork->transactional($found->shopId, function () use ($who, $found): array {
            $invitation = $this->invitations->get($found->id) ?? throw new NotFound('invitation not found');
            $shop = $this->shops->get($invitation->shopId, lock: true) ?? throw new NotFound('shop not found');
            $invitation->accept($who->userId, $who->email ?? '', $who->emailVerified, $this->clock->now());
            $shop->addMember($who->userId, $who->email ?? '', $invitation->role);
            $this->invitations->save($invitation);
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());

            return [$shop, $invitation->role];
        });
    }
}
