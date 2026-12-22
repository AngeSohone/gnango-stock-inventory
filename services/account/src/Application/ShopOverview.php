<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Invitation;
use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Security\Role;

/** A shop as the platform's administrators see it: owners, who is still to join, and the plan. */
final readonly class ShopOverview
{
    /** @param list<Invitation> $pending */
    public function __construct(public Shop $shop, public array $pending)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(\DateTimeImmutable $now): array
    {
        $owners = [];
        $members = 0;
        foreach ($this->shop->members() as $member) {
            if ($member->active) {
                ++$members;
                if ($member->role === Role::OWNER) {
                    $owners[] = $member->email;
                }
            }
        }
        $pendingOwner = null;
        foreach ($this->pending as $invitation) {
            if ($invitation->role === Role::OWNER) {
                $pendingOwner = $invitation->email;
                break;
            }
        }

        return [
            'id' => $this->shop->id,
            'name' => $this->shop->name(),
            'slug' => $this->shop->slug(),
            'country' => $this->shop->country,
            'market' => $this->shop->market()->value,
            'currency' => $this->shop->currency()->value,
            'tax_rate' => \Gnango\Account\Domain\Rates::format($this->shop->taxBp()),
            'owners' => $owners,
            'members' => $members,
            'pending_owner' => $pendingOwner,
            'product_types' => $this->shop->productTypes(),
            'subscription' => $this->shop->subscription($now),
        ];
    }
}
