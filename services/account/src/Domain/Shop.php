<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Security\Role;

/** A shop: the tenant. Its profile (what customers see and what sales charges), its team and its subscription. */
final class Shop extends AggregateRoot
{
    public const LANGUAGES = ['fr', 'en'];
    public const MAX_AMOUNT = 100_000_000; // minor units: far above any real fee, below any overflow

    /**
     * @param list<string>         $languages
     * @param list<string>         $productTypes
     * @param array<string, mixed> $manualPayments how the owner is paid directly: paypal, bank, paypal_merchant_id
     * @param list<Member>         $members
     */
    private function __construct(
        public readonly string $id,
        public readonly \DateTimeImmutable $createdAt,
        public readonly string $country,
        private string $name,
        private string $slug,
        private Currency $currency,
        private int $taxBp,
        private array $languages,
        private int $returnWindowDays,
        private int $deliveryFee,
        private ?int $freeDeliveryFrom,
        private ?int $expressFee,
        private ?string $logo,
        private ?string $siret,
        private array $manualPayments,
        private array $productTypes,
        private array $members,
        private int $version,
        private PlanSpec $spec,
        private SubscriptionStatus $status,
        private ?\DateTimeImmutable $endsAt,
        private int $subscriptionVersion,
        private ?string $stripeAccountId,
        private ?string $spiMerchantId,
        private ?string $paypalMerchantId,
        private ?\DateTimeImmutable $periodStart,
        /** @var array<string, bool> a feature an administrator switched on or off for this shop only */
        private array $overrides,
        private ?Suspension $suspension,
        private ?PendingPayout $pendingPayout = null,
        private ?string $stripeOnboardingId = null,
    ) {
    }

    /**
     * Opens a shop on the free demo for 30 days; the other services learn its profile and plan right away. With an owner
     * (self-service) they are its first member; without one an administrator opened it and the owner joins by invitation.
     *
     * @param list<mixed> $productTypes
     */
    public static function open(string $name, string $country, ?string $currency, string $slug, \DateTimeImmutable $now, array $productTypes = [], ?string $ownerId = null, ?string $ownerEmail = null, ?PlanSpec $starter = null): self
    {
        $country = Markets::normalise($country);
        $market = Markets::marketOf($country);
        $allowed = Markets::currencies($market);
        $chosen = $currency === null || $currency === '' ? $allowed[0] : (Currency::tryFrom($currency) ?? throw new InvalidValue('currency must be XOF, EUR or USD', 'currency'));
        self::checkCurrency($market, $chosen);
        $members = $ownerId === null ? [] : [new Member($ownerId, self::cleanEmail($ownerEmail ?? ''), Role::OWNER)];
        $shop = new self(
            Ids::new(), $now, $country, self::cleanName($name), Slug::check($slug), $chosen, Markets::defaultTaxBp($country),
            $market === Market::UEMOA ? ['fr', 'en'] : ['en', 'fr'], 7, 0, null, null, null, null, [],
            ProductTypes::clean($productTypes), $members, 1,
            $starter ?? Plan::STARTER->defaults(), SubscriptionStatus::TRIAL, $now->modify('+'.Plan::TRIAL_DAYS.' days'), 1, null, null, null, null, [], null,
        );
        $shop->record(new ShopCreated($shop->id, $shop->name, $chosen->value, $country, $market, $shop->slug, $shop->taxBp, $shop->productTypes, $shop->languages, $ownerId));
        foreach ($members as $member) {
            $shop->record(new MemberAdded($shop->id, $member->userId, $member->email, $member->role));
        }
        $shop->recordSubscription($now);

        return $shop;
    }

    /**
     * Rebuilds a stored shop: no validation (it was valid when saved) and no event.
     *
     * @param list<string>         $languages
     * @param list<string>         $productTypes
     * @param array<string, mixed> $manualPayments
     * @param list<Member>         $members
     * @param array<string, bool>  $overrides
     */
    public static function restore(
        string $id,
        \DateTimeImmutable $createdAt,
        string $country,
        string $name,
        string $slug,
        string $currency,
        int $taxBp,
        array $languages,
        int $returnWindowDays,
        int $deliveryFee,
        ?int $freeDeliveryFrom,
        ?int $expressFee,
        ?string $logo,
        ?string $siret,
        array $manualPayments,
        array $productTypes,
        array $members,
        int $version,
        Plan $plan = Plan::STARTER,
        SubscriptionStatus $status = SubscriptionStatus::TRIAL,
        ?\DateTimeImmutable $endsAt = null,
        int $subscriptionVersion = 0,
        ?string $stripeAccountId = null,
        ?string $spiMerchantId = null,
        ?string $paypalMerchantId = null,
        ?PlanSpec $spec = null,
        ?\DateTimeImmutable $periodStart = null,
        array $overrides = [],
        ?Suspension $suspension = null,
        ?PendingPayout $pendingPayout = null,
        ?string $stripeOnboardingId = null,
    ): self {
        return new self($id, $createdAt, $country, $name, $slug, Currency::from($currency), $taxBp, $languages, $returnWindowDays, $deliveryFee, $freeDeliveryFrom, $expressFee, $logo, $siret, $manualPayments, $productTypes, $members, $version, $spec ?? $plan->defaults(), $status, $endsAt, $subscriptionVersion, $stripeAccountId, $spiMerchantId, $paypalMerchantId, $periodStart, $overrides, $suspension, $pendingPayout, $stripeOnboardingId);
    }

    // -- profile ------------------------------------------------------------------------------------

    public function name(): string
    {
        return $this->name;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    public function currency(): Currency
    {
        return $this->currency;
    }

    public function market(): Market
    {
        return Markets::marketOf($this->country);
    }

    public function taxBp(): int
    {
        return $this->taxBp;
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->languages;
    }

    public function returnWindowDays(): int
    {
        return $this->returnWindowDays;
    }

    public function deliveryFee(): int
    {
        return $this->deliveryFee;
    }

    public function freeDeliveryFrom(): ?int
    {
        return $this->freeDeliveryFrom;
    }

    public function expressFee(): ?int
    {
        return $this->expressFee;
    }

    public function logo(): ?string
    {
        return $this->logo;
    }

    public function siret(): ?string
    {
        return $this->siret;
    }

    /** @return array<string, mixed> */
    public function manualPayments(): array
    {
        return $this->manualPayments;
    }

    /** @return list<string> */
    public function productTypes(): array
    {
        return $this->productTypes;
    }

    /** The profile version: what `If-Match` checks and `account.shop.updated.v1` carries. */
    public function version(): int
    {
        return $this->version;
    }

    /** Announces the shop as it is (account.shop.updated.v1): a consumer that started late builds its view. */
    public function republish(): void
    {
        $this->changed();
    }

    public function updateProfile(ProfilePatch $p): void
    {
        $manual = $this->manualPayments;
        if ($p->clearPaypal) {
            unset($manual['paypal']);
        } elseif ($p->paypal !== null) {
            $manual['paypal'] = PaymentDetails::paypal($p->paypal);
        }
        if ($p->clearBank) {
            unset($manual['bank']);
        } elseif ($p->bank !== null) {
            $manual['bank'] = PaymentDetails::bank($p->bank['holder'], $p->bank['account'], $p->bank['bic'] ?? null, $p->bank['name'] ?? null);
        }
        if ($p->siret !== null) {
            $this->siret = trim($p->siret) === '' ? null : PaymentDetails::siret($p->siret); // empty: remove
        }
        if ($p->clearLogo) {
            $this->logo = null;
        } elseif ($p->logo !== null) {
            if (strlen($p->logo) < 8 || strlen($p->logo) > 512 || !(str_starts_with($p->logo, 'https://') || str_starts_with($p->logo, 'http://'))) {
                throw new InvalidValue('the logo is the address of an uploaded image', 'logo');
            }
            $this->logo = $p->logo;
        }
        if ($p->name !== null) {
            $this->name = self::cleanName($p->name);
        }
        if ($p->slug !== null) {
            $this->slug = Slug::check($p->slug);
        }
        if ($p->currency !== null) {
            $currency = Currency::tryFrom($p->currency) ?? throw new InvalidValue('currency must be XOF, EUR or USD', 'currency');
            self::checkCurrency($this->market(), $currency);
            $this->currency = $currency;
        }
        if ($p->taxBp !== null) {
            $this->taxBp = $p->taxBp;
        }
        if ($p->languages !== null) {
            if ($p->languages === [] || array_diff($p->languages, self::LANGUAGES) !== []) {
                throw new InvalidValue('languages is a non-empty subset of fr, en', 'languages');
            }
            $this->languages = array_values(array_unique($p->languages));
        }
        if ($p->returnWindowDays !== null) {
            if ($p->returnWindowDays < 0 || $p->returnWindowDays > 90) {
                throw new InvalidValue('the return window is 0 to 90 days', 'return_window_days');
            }
            $this->returnWindowDays = $p->returnWindowDays;
        }
        if ($p->deliveryFee !== null) {
            if ($p->deliveryFee < 0 || $p->deliveryFee > self::MAX_AMOUNT) {
                throw new InvalidValue('the delivery fee is out of range', 'delivery_fee');
            }
            $this->deliveryFee = $p->deliveryFee;
        }
        if ($p->clearFreeDelivery) {
            $this->freeDeliveryFrom = null;
        } elseif ($p->freeDeliveryFrom !== null) {
            if ($p->freeDeliveryFrom <= 0 || $p->freeDeliveryFrom > self::MAX_AMOUNT) {
                throw new InvalidValue('the free delivery threshold is out of range', 'free_delivery_from');
            }
            $this->freeDeliveryFrom = $p->freeDeliveryFrom;
        }
        if ($p->clearExpress) {
            $this->expressFee = null;
        } elseif ($p->expressFee !== null) {
            if ($p->expressFee <= 0 || $p->expressFee > self::MAX_AMOUNT) {
                throw new InvalidValue('the express delivery fee is out of range', 'express_fee');
            }
            $this->expressFee = $p->expressFee;
        }
        $this->manualPayments = $manual;
        $this->changed();
    }

    /**
     * What the shop sells: announced with the profile, so the catalogue adds the missing categories.
     *
     * @param list<mixed> $types
     */
    public function setProductTypes(array $types): void
    {
        $this->productTypes = ProductTypes::clean($types);
        $this->changed();
    }

    public function rename(string $name): void
    {
        $this->name = self::cleanName($name);
        $this->changed();
    }

    private function changed(): void
    {
        ++$this->version;
        $this->record(new ShopUpdated($this->id, $this->version, $this->name, $this->slug, $this->currency->value, $this->country, $this->market(), $this->taxBp, $this->languages, $this->returnWindowDays, $this->deliveryFee, $this->freeDeliveryFrom, $this->expressFee, $this->productTypes, $this->logo, $this->manualPayments));
    }

    private static function checkCurrency(Market $market, Currency $currency): void
    {
        if (!in_array($currency, Markets::currencies($market), true)) {
            throw new InvalidValue($currency->value.' is not available in this market; use '.implode(', ', array_map(static fn (Currency $c): string => $c->value, Markets::currencies($market))), 'currency');
        }
    }

    private static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            throw new InvalidValue('the shop name has 2 to 120 characters', 'name');
        }

        return $name;
    }

    // -- members ------------------------------------------------------------------------------------

    /** @return list<Member> */
    public function members(): array
    {
        return $this->members;
    }

    public function member(string $userId): ?Member
    {
        foreach ($this->members as $member) {
            if ($member->userId === $userId) {
                return $member;
            }
        }

        return null;
    }

    public function roleOf(string $userId): ?Role
    {
        $member = $this->member($userId);

        return $member !== null && $member->active ? $member->role : null;
    }

    public function activeMembers(): int
    {
        return count(array_filter($this->members, static fn (Member $m): bool => $m->active));
    }

    public function addMember(string $userId, string $email, Role $role): void
    {
        self::checkRole($role);
        $email = self::cleanEmail($email);
        $existing = $this->member($userId);
        if ($existing !== null && $existing->active) {
            throw new AlreadyExists('this user is already a member of the shop');
        }
        $member = new Member($userId, $email, $role);
        $this->members = $existing === null ? [...$this->members, $member] : array_map(static fn (Member $m): Member => $m->userId === $userId ? $member : $m, $this->members);
        ++$this->version;
        $this->record(new MemberAdded($this->id, $userId, $email, $role));
    }

    public function changeMember(string $userId, ?Role $role, ?bool $active): void
    {
        $member = $this->member($userId) ?? throw new NotFound('member not found');
        if ($role !== null) {
            self::checkRole($role);
        }
        $changed = new Member($member->userId, $member->email, $role ?? $member->role, $active ?? $member->active);
        $members = array_map(static fn (Member $m): Member => $m->userId === $userId ? $changed : $m, $this->members);
        if (array_filter($members, static fn (Member $m): bool => $m->active && $m->role === Role::OWNER) === []) {
            throw new ShopMustHaveAnOwner('a shop must keep at least one active owner');
        }
        $this->members = $members;
        ++$this->version;
        $this->record(new MemberUpdated($this->id, $userId, $changed->role, $changed->active));
    }

    public static function checkRole(Role $role): Role
    {
        if ($role !== Role::OWNER && $role !== Role::VENDOR) {
            throw new InvalidValue('role must be owner or vendor', 'role');
        }

        return $role;
    }

    public static function cleanEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (!str_contains($email, '@') || strlen($email) > 254) {
            throw new InvalidValue('invalid email address', 'email');
        }

        return $email;
    }

    // -- subscription -------------------------------------------------------------------------------

    /**
     * An administrator sets the plan, the period and where the shop is paid (accounts they checked); `$overrides` switch a
     * feature on or off for this shop only (null puts it back to the plan's). The same call again re-sends the state to the other
     * services.
     *
     * @param array<string, bool|null> $overrides
     */
    public function changeSubscription(PlanSpec $spec, SubscriptionStatus $status, ?\DateTimeImmutable $endsAt, ?string $stripeAccountId, ?string $spiMerchantId, ?string $paypalMerchantId, \DateTimeImmutable $now, array $overrides = [], ?\DateTimeImmutable $periodStart = null): void
    {
        [$this->spec, $this->status, $this->endsAt] = [$spec, $status, $endsAt];
        if ($status !== SubscriptionStatus::SUSPENDED) {
            $this->suspension = null;
        }
        $this->periodStart = $periodStart ?? $this->periodStart;
        foreach ($overrides as $feature => $on) {
            if (!in_array($feature, Plan::FEATURES, true)) {
                throw new InvalidValue("unknown feature {$feature}", 'overrides');
            }
            if ($on === null) {
                unset($this->overrides[$feature]);
            } else {
                $this->overrides[$feature] = $on;
            }
        }
        $this->stripeAccountId = self::account($stripeAccountId, 'stripe_account_id');
        $this->spiMerchantId = self::account($spiMerchantId, 'spi_merchant_id');
        $this->paypalMerchantId = self::account($paypalMerchantId, 'paypal_merchant_id');
        ++$this->subscriptionVersion;
        $this->recordSubscription($now);
    }

    /**
     * An administrator's partial change: plan, demo end, paid period, feature switches and payment accounts. What is not given stays.
     *
     * @param array<string, bool|null> $overrides
     * @param ?array{bool, ?string}    $spi       [enabled, account id]
     * @param ?array{bool, ?string}    $stripe    [enabled, account id]
     */
    public function adjustSubscription(?PlanSpec $spec, ?\DateTimeImmutable $trialEndsAt, ?\DateTimeImmutable $periodStart, ?\DateTimeImmutable $periodEnd, array $overrides, ?array $spi, ?array $stripe, \DateTimeImmutable $now): void
    {
        $target = $spec ?? $this->spec;
        $paid = $target->plan !== Plan::STARTER;
        $wasPaid = $this->spec->plan !== Plan::STARTER;
        if ($trialEndsAt !== null && $paid) {
            throw new InvalidValue('the end of the demo only applies to the Starter plan', 'trial_ends_at');
        }
        if ($periodEnd !== null && !$paid) {
            throw new InvalidValue('the paid period only applies to the Standard and Business plans', 'period_end');
        }
        if ($paid && !$wasPaid && $periodEnd === null) {
            throw new InvalidValue('give the end of the paid period', 'period_end');
        }
        if (!$paid && $wasPaid && $trialEndsAt === null) {
            throw new InvalidValue('give the end of the demo', 'trial_ends_at');
        }
        $ends = $trialEndsAt ?? $periodEnd ?? $this->endsAt;
        $status = $this->status === SubscriptionStatus::SUSPENDED ? SubscriptionStatus::SUSPENDED : ($paid ? SubscriptionStatus::ACTIVE : SubscriptionStatus::TRIAL);
        $start = $periodStart ?? ($paid && !$wasPaid ? $now : null);
        $this->changeSubscription($target, $status, $ends, $this->switched($stripe, $this->stripeAccountId, 'stripe'), $this->switched($spi, $this->spiMerchantId, 'spi'), $this->paypalMerchantId, $now, $overrides, $start);
    }

    /** Announces the subscription again, as it is: a consumer that started late (or lost its data) catches up. */
    public function republishSubscription(\DateTimeImmutable $now): void
    {
        ++$this->subscriptionVersion;
        $this->recordSubscription($now);
    }

    /** @param ?array{bool, ?string} $switch */
    private function switched(?array $switch, ?string $current, string $field): ?string
    {
        if ($switch === null) {
            return $current;
        }
        [$enabled, $account] = $switch;
        if (!$enabled) {
            return null;
        }
        $account = $account === null || trim($account) === '' ? $current : $account;
        if ($account === null) {
            throw new InvalidValue("give the {$field} account to switch it on", $field);
        }

        return $account;
    }

    /**
     * A paid period: extends the running one (or starts today when it ended) and reopens a shop blocked for non-payment. A
     * suspension for another reason stays until an administrator lifts it.
     */
    public function applyPayment(PlanSpec $spec, int $months, \DateTimeImmutable $now): void
    {
        if ($spec->plan === Plan::STARTER) {
            throw new InvalidValue('the Starter demo is free: choose Standard or Business', 'plan');
        }
        if ($months < 1 || $months > 24) {
            throw new InvalidValue('pay for 1 to 24 months', 'months');
        }
        $running = $this->spec->plan !== Plan::STARTER && $this->endsAt !== null && $this->endsAt > $now && !$this->status->blocked();
        if ($this->suspension?->reason === SuspensionReason::NON_PAYMENT) {
            $this->suspension = null;
            ++$this->subscriptionVersion;
            $this->record(new SuspensionLifted($this->id, $this->subscriptionVersion, null));
        }
        $start = $running ? $this->endsAt : $now;
        $this->periodStart = $running ? $this->periodStart : $now;
        $this->endsAt = Months::add($start, $months);
        $this->spec = $spec;
        if ($this->suspension === null) {
            $this->status = SubscriptionStatus::ACTIVE;
        }
        ++$this->subscriptionVersion;
        $this->recordSubscription($now);
    }

    public function suspend(SuspensionReason $reason, ?string $note, string $by, \DateTimeImmutable $now): void
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);
        if ($note !== null && mb_strlen($note) > 500) {
            throw new InvalidValue('the note is limited to 500 characters', 'note');
        }
        $this->suspension = new Suspension($reason, $now, $by, $note);
        $this->status = SubscriptionStatus::SUSPENDED;
        ++$this->subscriptionVersion;
        $this->record(new SuspensionApplied($this->id, $this->subscriptionVersion, $reason, $note, $by));
        $this->recordSubscription($now);
    }

    /** Lifts the suspension. A period that ended still blocks the shop: record a payment for that. */
    public function reinstate(?string $by, \DateTimeImmutable $now): void
    {
        if ($this->status !== SubscriptionStatus::SUSPENDED && $this->suspension === null) {
            return;
        }
        $this->suspension = null;
        $this->status = $this->spec->plan === Plan::STARTER ? SubscriptionStatus::TRIAL : SubscriptionStatus::ACTIVE;
        ++$this->subscriptionVersion;
        $this->record(new SuspensionLifted($this->id, $this->subscriptionVersion, $by));
        $this->recordSubscription($now);
    }

    public function subscriptionVersion(): int
    {
        return $this->subscriptionVersion;
    }

    public function plan(): Plan
    {
        return $this->spec->plan;
    }

    public function spec(): PlanSpec
    {
        return $this->spec;
    }

    public function periodStart(): ?\DateTimeImmutable
    {
        return $this->periodStart;
    }

    /** @return array<string, bool> */
    public function overrides(): array
    {
        return $this->overrides;
    }

    public function suspension(): ?Suspension
    {
        return $this->suspension;
    }

    public function status(): SubscriptionStatus
    {
        return $this->status;
    }

    public function endsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    /** The stored status, except that a demo or a paid period that ended is expired even before anyone noticed. */
    public function statusAt(\DateTimeImmutable $now): SubscriptionStatus
    {
        if ($this->status->blocked()) {
            return $this->status;
        }

        return $this->endsAt !== null && $now >= $this->endsAt ? SubscriptionStatus::EXPIRED : $this->status;
    }

    /** @return list<string> nothing while the shop is blocked */
    public function featuresAt(\DateTimeImmutable $now): array
    {
        if ($this->statusAt($now)->blocked()) {
            return [];
        }
        $granted = array_fill_keys($this->spec->features, true);
        foreach ($this->overrides as $feature => $on) {
            if ($on) {
                $granted[$feature] = true;
            } else {
                unset($granted[$feature]);
            }
        }

        return array_values(array_intersect(Plan::FEATURES, array_keys($granted)));
    }

    /** One more person (a member or a pending invitation) must fit in the plan. */
    public function checkRoomForOneMore(int $taken): void
    {
        $limit = $this->spec->maxUsers;
        if ($limit !== null && $taken >= $limit) {
            throw new PlanLimitReached("the {$this->spec->plan->value} plan allows {$limit} users");
        }
    }

    public function stripeAccountId(): ?string
    {
        return $this->stripeAccountId;
    }

    public function spiMerchantId(): ?string
    {
        return $this->spiMerchantId;
    }

    public function paypalMerchantId(): ?string
    {
        return $this->paypalMerchantId;
    }

    public function pendingPayout(): ?PendingPayout
    {
        return $this->pendingPayout;
    }

    public function stripeOnboardingId(): ?string
    {
        return $this->stripeOnboardingId;
    }

    /** How the shop is paid out, by market (SPI through the BCEAO in the UEMOA, Stripe elsewhere). */
    public function payoutProvider(): string
    {
        return $this->market() === Market::UEMOA ? 'spi' : 'stripe';
    }

    /**
     * The owner enters where the shop is paid. With `$confirmation` online payments stop until an owner confirms it from the
     * link emailed to them (a stolen session cannot redirect the money silently): the new account waits as pending and the
     * previous one is no longer announced. Returns the link's secret, or null when the account is active at once (no e-mail
     * could be sent) or nothing changed.
     */
    public function submitPayoutAccount(string $accountId, bool $confirmation, string $by, \DateTimeImmutable $now): ?string
    {
        $provider = $this->payoutProvider();
        $account = $provider === 'spi' ? self::spiId($accountId) : self::stripeId($accountId);
        $current = $provider === 'spi' ? $this->spiMerchantId : $this->stripeAccountId;
        if ($current === $account) {
            return null; // unchanged and already active
        }
        $secret = null;
        if ($confirmation) {
            $secret = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
            $this->pendingPayout = new PendingPayout($provider, $account, hash('sha256', $secret), $now->modify('+24 hours'), $now, $by);
            $this->activate($provider, null);
        } else {
            $this->pendingPayout = null;
            $this->activate($provider, $account);
        }
        ++$this->subscriptionVersion;
        $this->record(new PayoutAccountSubmitted($this->id, $this->subscriptionVersion, $provider, self::hint($account), $by));
        $this->recordSubscription($now); // announced: sales stops offering online payment until it is confirmed

        return $secret;
    }

    /** The owner opened the emailed link: the account becomes active. One use, limited in time. */
    public function confirmPayoutAccount(string $secret, \DateTimeImmutable $now): void
    {
        $pending = $this->pendingPayout;
        if ($pending === null || $now >= $pending->expiresAt || !hash_equals($pending->hash, hash('sha256', $secret))) {
            throw new InvalidValue('this confirmation link is not valid any more: enter the account again', 'token');
        }
        $this->pendingPayout = null;
        $this->activate($pending->provider, $pending->accountId);
        ++$this->subscriptionVersion;
        $this->recordSubscription($now);
    }

    /** Gnango created the shop's Stripe account itself: it is kept, off until the owner finishes Stripe's form. */
    public function attachStripeAccount(string $accountId, \DateTimeImmutable $now): void
    {
        if ($this->payoutProvider() !== 'stripe') {
            throw new InvalidValue('this shop is paid through SPI, not Stripe', 'stripe');
        }
        $this->stripeOnboardingId = self::stripeId($accountId);
        ++$this->subscriptionVersion;
        $this->recordSubscription($now);
    }

    /** Stripe says the account can take payments: card payments turn on. */
    public function activateStripeAccount(\DateTimeImmutable $now): void
    {
        if ($this->stripeOnboardingId === null && $this->stripeAccountId === null) {
            throw new InvalidValue('no Stripe account yet', 'stripe');
        }
        if ($this->stripeAccountId !== null && ($this->stripeOnboardingId === null || $this->stripeOnboardingId === $this->stripeAccountId)) {
            return;
        }
        $this->stripeAccountId = $this->stripeOnboardingId;
        ++$this->subscriptionVersion;
        $this->recordSubscription($now);
    }

    /** The owner connected (or disconnected) their PayPal business account: payments to it are then confirmed by PayPal itself. */
    public function connectPaypal(?string $merchantId, \DateTimeImmutable $now): void
    {
        $merchant = $merchantId === null || $merchantId === '' ? null : strtoupper($merchantId);
        if ($merchant !== null && preg_match('/^[A-Z0-9]{8,20}$/', $merchant) !== 1) {
            throw new InvalidValue('invalid PayPal merchant id', 'paypal_merchant_id');
        }
        if ($merchant === $this->paypalMerchantId) {
            return;
        }
        $this->paypalMerchantId = $merchant;
        ++$this->subscriptionVersion;
        $this->recordSubscription($now);
    }

    private function activate(string $provider, ?string $account): void
    {
        if ($provider === 'spi') {
            $this->spiMerchantId = $account;
        } else {
            $this->stripeAccountId = $account;
        }
    }

    private static function hint(string $account): string
    {
        return strlen($account) > 6 ? '…'.substr($account, -4) : '…';
    }

    private static function spiId(string $value): string
    {
        $value = trim($value);
        if (mb_strlen($value) < 3 || mb_strlen($value) > 120 || preg_match('/[\x00-\x1f]/', $value) === 1) {
            throw new InvalidValue('the SPI merchant id has 3 to 120 characters', 'account_id');
        }

        return $value;
    }

    private static function stripeId(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^acct_[A-Za-z0-9]{8,64}$/', $value) !== 1) {
            throw new InvalidValue('a Stripe connected account id looks like acct_1A2b3C…', 'account_id');
        }

        return $value;
    }

    private function recordSubscription(\DateTimeImmutable $now): void
    {
        $this->record(new SubscriptionChanged($this->id, $this->subscriptionVersion, $this->spec->plan, $this->statusAt($now), $this->endsAt, $this->featuresAt($now), $this->spec->maxUsers, $this->spec->maxProducts, $this->stripeAccountId, $this->spiMerchantId, $this->paypalMerchantId));
    }

    /** Identifiers, never secrets: a short token. */
    private static function account(?string $value, string $field): ?string
    {
        $value = $value === null ? null : trim($value);
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_.@:-]{1,100}$/', $value) !== 1) {
            throw new InvalidValue('an account identifier has 1 to 100 letters, digits or _ . @ : -', $field);
        }

        return $value;
    }

    /** @return array<string, mixed> */
    public function toArray(\DateTimeImmutable $now): array
    {
        $manual = $this->manualPayments;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'country' => $this->country,
            'market' => $this->market()->value,
            'currency' => $this->currency->value,
            'tax_rate' => Rates::format($this->taxBp),
            'languages' => $this->languages,
            'return_window_days' => $this->returnWindowDays,
            'delivery_fee' => $this->deliveryFee,
            'free_delivery_from' => $this->freeDeliveryFrom,
            'express_fee' => $this->expressFee,
            'product_types' => $this->productTypes,
            'logo' => $this->logo,
            'paypal' => $manual['paypal'] ?? null,
            'paypal_connected' => $this->paypalMerchantId !== null,
            'bank' => $manual['bank'] ?? null,
            'siret' => $this->siret,
            'version' => $this->version,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'subscription' => $this->subscription($now),
        ];
    }

    /** @return array<string, mixed> */
    public function subscription(\DateTimeImmutable $now): array
    {
        $status = $this->statusAt($now);
        $paid = $this->spec->plan !== Plan::STARTER;

        return [
            'plan' => $this->spec->plan->value,
            'status' => $status->value,
            'blocked' => $status->blocked(),
            'suspension' => $this->suspension?->toArray(),
            'trial_ends_at' => $paid ? null : $this->endsAt?->format(\DATE_ATOM),
            'period_start' => $this->periodStart?->format(\DATE_ATOM),
            'period_end' => $paid ? $this->endsAt?->format(\DATE_ATOM) : null,
            'ends_at' => $this->endsAt?->format(\DATE_ATOM),
            'features' => $this->featuresAt($now),
            'overrides' => $this->overrides === [] ? new \stdClass() : $this->overrides,
            'max_users' => $this->spec->maxUsers,
            'max_products' => $this->spec->maxProducts,
            'payout_provider' => $this->payoutProvider(),
            'payout_pending' => $this->pendingPayout?->toArray(),
            'stripe_onboarding_id' => $this->stripeOnboardingId,
            'stripe_account_id' => $this->stripeAccountId,
            'spi_merchant_id' => $this->spiMerchantId,
            'paypal_merchant_id' => $this->paypalMerchantId,
            'version' => $this->subscriptionVersion,
        ];
    }
}
