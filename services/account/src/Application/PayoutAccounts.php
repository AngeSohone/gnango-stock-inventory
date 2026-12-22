<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Kernel\Security\Role;

/** Where the shop is paid: the account an owner types (confirmed by e-mail), and the Stripe and PayPal connections. */
final readonly class PayoutAccounts
{
    public function __construct(
        private ShopRepository $shops,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
        private Mailer $mailer,
        private StripeOnboarding $stripe,
        private PayPalOnboarding $paypal,
        private string $webAppUrl = 'http://localhost:5173',
    ) {
    }

    /**
     * The owner enters the account the shop is paid on. With a mailer, online payments stay off until an owner confirms it
     * from the emailed link, so a stolen session cannot redirect the money silently.
     *
     * @return array<string, mixed> the subscription
     */
    public function submit(Actor $actor, string $accountId, int $expectedVersion): array
    {
        $actor->require(Permission::PAYOUTS_MANAGE);
        [$shop, $secret, $owners] = $this->unitOfWork->transactional($actor->shop(), function () use ($actor, $accountId, $expectedVersion): array {
            $shop = $this->shops->get($actor->shop(), lock: true) ?? throw new NotFound('shop not found');
            if ($shop->subscriptionVersion() !== $expectedVersion) {
                throw new VersionConflict("the subscription was modified (current version {$shop->subscriptionVersion()})");
            }
            $owners = $this->owners($shop);
            $secret = $shop->submitPayoutAccount($accountId, $this->mailer->enabled() && $owners !== [], $actor->userId, $this->clock->now());
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());

            return [$shop, $secret, $owners];
        });
        $pending = $shop->pendingPayout();
        if ($secret !== null && $pending !== null) {
            // after the commit: a slow mail server must not hold the transaction, and a failed mail must not undo the account
            $link = rtrim($this->webAppUrl, '/').'/payout/confirm/'.$shop->id.'.'.$secret;
            $hint = $pending->toArray()['account_hint'];
            foreach ($owners as $email) {
                $this->mailer->sendPayoutConfirmation($email, $shop->name(), $pending->provider, $hint, $link, $shop->languages()[0] ?? 'fr');
            }
        }

        return $shop->subscription($this->clock->now());
    }

    /**
     * The owner opened the emailed link `<shop id>.<secret>`: the account is active. The link itself is the credential.
     *
     * @return array<string, mixed> the subscription
     */
    public function confirm(string $token): array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $parts[0]) !== 1 || $parts[1] === '' || strlen($parts[1]) > 100) {
            throw new NotFound('this confirmation link is unknown');
        }
        [$shopId, $secret] = $parts;

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $secret): array {
            $shop = $this->shops->get($shopId, lock: true) ?? throw new NotFound('this confirmation link is unknown');
            $shop->confirmPayoutAccount($secret, $this->clock->now());
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());

            return $shop->subscription($this->clock->now());
        });
    }

    /** The owner starts connecting PayPal: returns PayPal's sign-up page. */
    public function startPaypal(Actor $actor): string
    {
        $actor->require(Permission::PAYOUTS_MANAGE);

        return $this->paypal->signupLink($actor->shop(), rtrim($this->webAppUrl, '/').'/connect/paypal/return');
    }

    /**
     * The owner is back from PayPal: the merchant id is found again from the tracking id we gave PayPal, never from the browser.
     *
     * @return array{bool, Shop} ready, and the shop as it is now
     */
    public function finishPaypal(Actor $actor): array
    {
        $actor->require(Permission::PAYOUTS_MANAGE);
        [$merchant, $ready] = $this->paypal->status($actor->shop());

        return $this->unitOfWork->transactional($actor->shop(), function () use ($actor, $merchant, $ready): array {
            $shop = $this->shops->get($actor->shop(), lock: true) ?? throw new NotFound('shop not found');
            if ($merchant !== null && $ready) {
                $shop->connectPaypal($merchant, $this->clock->now());
                $this->shops->update($shop);
                $this->events->publish($shop->pullEvents());
            }

            return [$ready && $merchant !== null, $shop];
        });
    }

    public function disconnectPaypal(Actor $actor): void
    {
        $actor->require(Permission::PAYOUTS_MANAGE);
        $this->unitOfWork->transactional($actor->shop(), function () use ($actor): void {
            $shop = $this->shops->get($actor->shop(), lock: true) ?? throw new NotFound('shop not found');
            $shop->connectPaypal(null, $this->clock->now());
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());
        });
    }

    /** The owner asks to take card payments: Gnango creates the shop's Stripe account (once) and returns Stripe's form. */
    public function startStripe(Actor $actor): string
    {
        $actor->require(Permission::PAYOUTS_MANAGE);
        $accountId = $this->unitOfWork->transactional($actor->shop(), function () use ($actor): string {
            $shop = $this->shops->get($actor->shop(), lock: true) ?? throw new NotFound('shop not found');
            $existing = $shop->stripeOnboardingId() ?? $shop->stripeAccountId();
            if ($existing !== null) {
                return $existing;
            }
            if ($shop->payoutProvider() !== 'stripe') {
                throw new PermissionDenied('this shop is paid through SPI, not Stripe');
            }
            $owner = $this->owners($shop)[0] ?? null;
            $created = $this->stripe->createAccount($shop->id, strtoupper($shop->country), $owner, $shop->name());
            $shop->attachStripeAccount($created, $this->clock->now());
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());

            return $created;
        });
        $base = rtrim($this->webAppUrl, '/');

        return $this->stripe->onboardingLink($accountId, $base.'/connect/stripe/return', $base.'/connect/stripe/refresh');
    }

    /**
     * The owner is back from Stripe's form: card payments turn on if Stripe says the account is ready.
     *
     * @return array{bool, Shop}
     */
    public function finishStripe(Actor $actor): array
    {
        $actor->require(Permission::PAYOUTS_MANAGE);

        return $this->unitOfWork->transactional($actor->shop(), function () use ($actor): array {
            $shop = $this->shops->get($actor->shop(), lock: true) ?? throw new NotFound('shop not found');
            $accountId = $shop->stripeOnboardingId() ?? $shop->stripeAccountId();
            if ($accountId === null) {
                return [false, $shop];
            }
            $ready = $this->stripe->isReady($accountId);
            if ($ready) {
                $shop->activateStripeAccount($this->clock->now());
                $this->shops->update($shop);
                $this->events->publish($shop->pullEvents());
            }

            return [$ready, $shop];
        });
    }

    /** @return list<string> the active owners' e-mail addresses, sorted */
    private function owners(Shop $shop): array
    {
        $emails = [];
        foreach ($shop->members() as $member) {
            if ($member->active && $member->role === Role::OWNER && $member->email !== '') {
                $emails[] = $member->email;
            }
        }
        sort($emails);

        return $emails;
    }
}
