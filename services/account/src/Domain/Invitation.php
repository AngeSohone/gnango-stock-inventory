<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Security\Role;

/** An invitation to join a shop: a one-time token valid for a few days, accepted only by the verified account of that email. */
final class Invitation extends AggregateRoot
{
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $email,
        public readonly Role $role,
        public readonly string $token,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly string $invitedBy,
        private InvitationStatus $status,
        private ?string $acceptedBy,
    ) {
    }

    public static function create(Shop $shop, string $email, Role $role, string $invitedBy, \DateTimeImmutable $now, int $ttlDays): self
    {
        $email = Shop::cleanEmail($email);
        Shop::checkRole($role);
        foreach ($shop->members() as $member) {
            if ($member->active && $member->email === $email) {
                throw new AlreadyExists('this person is already a member of the shop');
            }
        }
        $invitation = new self(Ids::new(), $shop->id, $email, $role, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), $now->modify("+{$ttlDays} days"), $invitedBy, InvitationStatus::PENDING, null);
        $invitation->record(new MemberInvited($shop->id, $invitation->id, $email, $role, $invitation->token, $invitation->expiresAt, $shop->name()));

        return $invitation;
    }

    public static function restore(string $id, string $shopId, string $email, Role $role, string $token, \DateTimeImmutable $expiresAt, string $invitedBy, InvitationStatus $status, ?string $acceptedBy): self
    {
        return new self($id, $shopId, $email, $role, $token, $expiresAt, $invitedBy, $status, $acceptedBy);
    }

    public function status(): InvitationStatus
    {
        return $this->status;
    }

    public function acceptedBy(): ?string
    {
        return $this->acceptedBy;
    }

    public function accept(string $userId, string $email, bool $emailVerified, \DateTimeImmutable $now): void
    {
        if ($this->status !== InvitationStatus::PENDING) {
            throw new InvitationInvalid("invitation is {$this->status->value}");
        }
        if ($now > $this->expiresAt) {
            throw new InvitationInvalid('invitation has expired');
        }
        if (!$emailVerified || Shop::cleanEmail($email) !== $this->email) {
            throw new PermissionDenied('sign in with the verified account the invitation was sent to');
        }
        $this->status = InvitationStatus::ACCEPTED;
        $this->acceptedBy = $userId;
    }

    public function revoke(): void
    {
        if ($this->status !== InvitationStatus::PENDING) {
            throw new InvitationInvalid("invitation is {$this->status->value}");
        }
        $this->status = InvitationStatus::REVOKED;
    }

    /** @return array<string, mixed> the token is only shown by the invite call, as a link */
    public function toArray(?string $acceptUrl = null): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'role' => $this->role->value,
            'status' => $this->status->value,
            'expires_at' => $this->expiresAt->format(\DATE_ATOM),
            'accept_url' => $acceptUrl,
        ];
    }
}
