<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Security\Role;

/** Carries the one-time accept token: the mail sender needs it, nobody else should keep it. */
final readonly class MemberInvited extends ShopEvent
{
    public function __construct(string $shopId, public string $invitationId, public string $email, public Role $role, public string $acceptToken, public \DateTimeImmutable $expiresAt, public string $shopName)
    {
        parent::__construct($shopId);
    }

    public function type(): string
    {
        return 'account.member.invited.v1';
    }

    public function subject(): string
    {
        return $this->invitationId;
    }

    public function data(): array
    {
        return [
            'shop_id' => $this->shopId,
            'invitation_id' => $this->invitationId,
            'email' => $this->email,
            'role' => $this->role->value,
            'accept_token' => $this->acceptToken,
            'expires_at' => $this->expiresAt->format(\DATE_ATOM),
            'shop_name' => $this->shopName,
        ];
    }
}
