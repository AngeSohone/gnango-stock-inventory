<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Invitation;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\Slug;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Kernel\Security\Role;
use Psr\Log\LoggerInterface;

/** Shop administration by the platform's administrators: shops and their owners, plans, demo and paid periods, feature switches. */
final readonly class PlatformShops
{
    public function __construct(
        private ShopRepository $shops,
        private InvitationRepository $invitations,
        private PlanCatalogue $plans,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
        private Mailer $mailer,
        private AccountProvisioner $provisioner,
        private string $webAppUrl = 'http://localhost:5173',
        private int $ttlDays = 7,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return list<ShopOverview> */
    public function list(Actor $actor, ?string $query = null): array
    {
        $actor->require(Permission::SHOPS_MANAGE);
        $overviews = $this->unitOfWork->system(function (): array {
            $all = [];
            foreach ($this->shops->all() as $shop) {
                $all[] = new ShopOverview($shop, $this->invitations->pendingForShop($shop->id));
            }

            return $all;
        });
        $needle = mb_strtolower(trim((string) $query));
        if ($needle === '') {
            return $overviews;
        }

        return array_values(array_filter($overviews, static function (ShopOverview $o) use ($needle): bool {
            if (str_contains(mb_strtolower($o->shop->name()), $needle)) {
                return true;
            }
            foreach ($o->shop->members() as $member) {
                if (str_contains($member->email, $needle)) {
                    return true;
                }
            }
            foreach ($o->pending as $invitation) {
                if (str_contains($invitation->email, $needle)) {
                    return true;
                }
            }

            return false;
        }));
    }

    public function get(Actor $actor, string $shopId): ShopOverview
    {
        $actor->require(Permission::SHOPS_MANAGE);

        return $this->unitOfWork->system(fn (): ShopOverview => $this->overview($this->shops->get($shopId) ?? throw new NotFound('shop not found')));
    }

    /** The address stays: links and QR codes keep working. */
    public function rename(Actor $actor, string $shopId, string $name): ShopOverview
    {
        return $this->change($actor, $shopId, static function (Shop $shop) use ($name): void {
            $shop->rename($name);
        });
    }

    /**
     * What the shop sells: the catalogue adds a category for each new type.
     *
     * @param list<mixed> $types
     */
    public function setProductTypes(Actor $actor, string $shopId, array $types): ShopOverview
    {
        return $this->change($actor, $shopId, static function (Shop $shop) use ($types): void {
            $shop->setProductTypes($types);
        });
    }

    /**
     * Plan, demo end, paid period, feature switches and payment accounts: what is not given stays.
     *
     * @param array<string, bool|null> $overrides
     * @param ?array{bool, ?string}    $spi
     * @param ?array{bool, ?string}    $stripe
     */
    public function changeSubscription(Actor $actor, string $shopId, ?int $expectedVersion, ?Plan $plan, ?\DateTimeImmutable $trialEndsAt, ?\DateTimeImmutable $periodStart, ?\DateTimeImmutable $periodEnd, array $overrides, ?array $spi, ?array $stripe): ShopOverview
    {
        return $this->change($actor, $shopId, function (Shop $shop) use ($expectedVersion, $plan, $trialEndsAt, $periodStart, $periodEnd, $overrides, $spi, $stripe): void {
            if ($expectedVersion !== null && $expectedVersion !== $shop->subscriptionVersion()) {
                throw new VersionConflict("the subscription was modified (current version {$shop->subscriptionVersion()})");
            }
            $shop->adjustSubscription($plan === null ? null : $this->plans->spec($plan), $trialEndsAt, $periodStart, $periodEnd, $overrides, $spi, $stripe, $this->clock->now());
        });
    }

    /**
     * Opens a shop and invites its owner: the Business plan (every feature, no limit) for the length of the trial by default.
     *
     * @param list<mixed> $productTypes
     *
     * @return array{ShopOverview, Invitation}
     */
    public function createForOwner(Actor $actor, string $name, string $country, string $ownerEmail, ?string $currency = null, int $trialDays = Plan::TRIAL_DAYS, Plan $plan = Plan::BUSINESS, array $productTypes = []): array
    {
        $actor->require(Permission::SHOPS_MANAGE);
        if ($trialDays < 1 || $trialDays > 365) {
            throw new \Gnango\Kernel\Error\InvalidValue('the trial lasts 1 to 365 days', 'trial_days');
        }
        $now = $this->clock->now();

        return $this->unitOfWork->system(function () use ($actor, $name, $country, $ownerEmail, $currency, $trialDays, $plan, $productTypes, $now): array {
            $slug = Slug::firstFree($name, fn (string $candidate): bool => $this->shops->slugTaken($candidate));
            $shop = Shop::open($name, $country, $currency, $slug, $now, $productTypes, null, null, $this->plans->spec(Plan::STARTER));
            if ($plan !== Plan::STARTER) {
                // a paid plan has a period, not a trial: the administrator grants it for the length of the trial
                $shop->adjustSubscription($this->plans->spec($plan), null, $now, $now->modify("+{$trialDays} days"), [], null, null, $now);
            } elseif ($trialDays !== Plan::TRIAL_DAYS) {
                $shop->adjustSubscription(null, $now->modify("+{$trialDays} days"), null, null, [], null, null, $now);
            }
            $invitation = Invitation::create($shop, $ownerEmail, Role::OWNER, $actor->userId, $now, $this->ttlDays);
            $this->shops->add($shop);
            $this->invitations->add($invitation);
            $this->events->publish([...$shop->pullEvents(), ...$invitation->pullEvents()]);

            return [new ShopOverview($shop, [$invitation]), $invitation];
        });
    }

    /**
     * Creates the owner's sign-in account (when configured) and e-mails the invitation with its temporary password. Called after
     * the shop is saved: a provisioning or mail failure never blocks the invitation, whose link the caller already has.
     *
     * @return bool whether a mail was sent
     */
    public function inviteOwner(Shop $shop, Invitation $invitation): bool
    {
        if (!$this->mailer->enabled()) {
            return false;
        }
        $password = null;
        if ($this->provisioner->enabled()) {
            try {
                $password = $this->provisioner->provision($invitation->email);
            } catch (\Throwable $e) {
                $this->logger?->error('owner account not created: '.$e->getMessage());
            }
        }
        $this->mailer->sendInvitation($invitation->email, $shop->name(), $invitation->role->value, $this->invitationLink($invitation), $shop->languages()[0] ?? 'fr', $this->ttlDays, $password);

        return true;
    }

    public function invitationLink(Invitation $invitation): string
    {
        return rtrim($this->webAppUrl, '/').'/invitations/'.$invitation->token;
    }

    /**
     * Operations: announce every shop's profile and subscription again, so a new or rebuilt consumer gets names, currencies and
     * plan features. Consumers keep only the newest version, so this is safe to repeat.
     */
    public function republishAll(Actor $actor): int
    {
        $actor->require(Permission::SHOPS_MANAGE);
        $ids = $this->unitOfWork->system(fn (): array => array_map(static fn (Shop $s): string => $s->id, $this->shops->all()));
        foreach ($ids as $id) {
            $this->unitOfWork->transactional($id, function () use ($id): void {
                $shop = $this->shops->get($id, lock: true);
                if ($shop === null) {
                    return;
                }
                $shop->republish();
                $shop->republishSubscription($this->clock->now());
                $this->shops->update($shop);
                $this->events->publish($shop->pullEvents());
            });
        }

        return count($ids);
    }

    private function overview(Shop $shop): ShopOverview
    {
        return new ShopOverview($shop, $this->invitations->pendingForShop($shop->id));
    }

    /** @param callable(Shop): void $change */
    private function change(Actor $actor, string $shopId, callable $change): ShopOverview
    {
        $actor->require(Permission::SHOPS_MANAGE);

        return $this->unitOfWork->system(function () use ($shopId, $change): ShopOverview {
            $shop = $this->shops->get($shopId, lock: true) ?? throw new NotFound('shop not found');
            $change($shop);
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());

            return $this->overview($shop);
        });
    }
}
