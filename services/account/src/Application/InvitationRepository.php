<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Invitation;

interface InvitationRepository
{
    public function add(Invitation $invitation): void;

    public function get(string $id): ?Invitation;

    /** The token is the key of the link: looked up as the system, before the shop is known. */
    public function byToken(string $token): ?Invitation;

    /** @return list<Invitation> */
    public function pendingForShop(string $shopId): array;

    public function save(Invitation $invitation): void;
}
