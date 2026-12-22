<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\InvitationRepository;
use Gnango\Account\Domain\Invitation;
use Gnango\Account\Domain\InvitationStatus;

final class InMemoryInvitationRepository implements InvitationRepository
{
    /** @var array<string, Invitation> */
    private array $invitations = [];

    public function add(Invitation $invitation): void
    {
        $this->invitations[$invitation->id] = $invitation;
    }

    public function get(string $id): ?Invitation
    {
        return $this->invitations[$id] ?? null;
    }

    public function byToken(string $token): ?Invitation
    {
        foreach ($this->invitations as $invitation) {
            if (hash_equals($invitation->token, $token)) {
                return $invitation;
            }
        }

        return null;
    }

    public function pendingForShop(string $shopId): array
    {
        return array_values(array_filter($this->invitations, static fn (Invitation $i): bool => $i->shopId === $shopId && $i->status() === InvitationStatus::PENDING));
    }

    public function save(Invitation $invitation): void
    {
        $this->invitations[$invitation->id] = $invitation;
    }
}
