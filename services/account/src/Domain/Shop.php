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
        private Plan $plan,
        private SubscriptionStatus $status,
        private ?\DateTimeImmutable $endsAt,
        private int $subscriptionVersion,
        private ?string $stripeAccountId,
        private ?string $spiMerchantId,
        private ?string $paypalMerchantId,
    ) {
    }

    /**
     * Opens a shop on the free demo for 30 days; the other services learn its profile and plan right away. With an owner
     * (self-service) they are its first member; without one an administrator opened it and the owner joins by invitation.
     *
     * @param list<mixed> $productTypes
     */
    public static function open(string $name, string $country, ?string $currency, string $slug, \DateTimeImmutable $now, array $productTypes = [], ?string $ownerId = null, ?string $ownerEmail = null): self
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
            Plan::STARTER, SubscriptionStatus::TRIAL, $now->modify('+'.Plan::TRIAL_DAYS.' days'), 1, null, null, null,
        );
        $shop->record(new ShopCreated($shop->id, $shop->name, $chosen->value, $country, $market, $shop->slug, $shop->taxBp, $shop->productTypes, $shop->languages, $ownerId));
        foreach ($members as $member) {
            $shop->record(new MemberAdded($shop->id, $member->userId, $member->email, $member->role));
        }
        $shop->recordSubscription();

        return $shop;
    }

    /**
     * Rebuilds a stored shop: no validation (it was valid when saved) and no event.
     *
     * @param list<string>         $languages
     * @param list<string>         $productTypes
     * @param array<string, mixed> $manualPayments
     * @param list<Member>         $members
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
    ): self {
        return new self($id, $createdAt, $country, $name, $slug, Currency::from($currency), $taxBp, $languages, $returnWindowDays, $deliveryFee, $freeDeliveryFrom, $expressFee, $logo, $siret, $manualPayments, $productTypes, $members, $version, $plan, $status, $endsAt, $subscriptionVersion, $stripeAccountId, $spiMerchantId, $paypalMerchantId);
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
     * An administrator sets the plan, the period and where the shop is paid (accounts they checked). The same call
     * again re-sends the state to the other services.
     */
    public function changeSubscription(Plan $plan, SubscriptionStatus $status, ?\DateTimeImmutable $endsAt, ?string $stripeAccountId, ?string $spiMerchantId, ?string $paypalMerchantId): void
    {
        [$this->plan, $this->status, $this->endsAt] = [$plan, $status, $endsAt];
        $this->stripeAccountId = self::account($stripeAccountId, 'stripe_account_id');
        $this->spiMerchantId = self::account($spiMerchantId, 'spi_merchant_id');
        $this->paypalMerchantId = self::account($paypalMerchantId, 'paypal_merchant_id');
        ++$this->subscriptionVersion;
        $this->recordSubscription();
    }

    public function subscriptionVersion(): int
    {
        return $this->subscriptionVersion;
    }

    public function plan(): Plan
    {
        return $this->plan;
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
        return $this->statusAt($now)->blocked() ? [] : $this->plan->features();
    }

    /** One more person (a member or a pending invitation) must fit in the plan. */
    public function checkRoomForOneMore(int $taken): void
    {
        $limit = $this->plan->maxUsers();
        if ($limit !== null && $taken >= $limit) {
            throw new PlanLimitReached("the {$this->plan->value} plan allows {$limit} users");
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

    private function recordSubscription(): void
    {
        $this->record(new SubscriptionChanged($this->id, $this->subscriptionVersion, $this->plan, $this->status, $this->endsAt, $this->stripeAccountId, $this->spiMerchantId, $this->paypalMerchantId));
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
    public function toArray(): array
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
            'paypal_connected' => isset($manual['paypal_merchant_id']),
            'bank' => $manual['bank'] ?? null,
            'siret' => $this->siret,
            'version' => $this->version,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'subscription' => [
                'plan' => $this->plan->value,
                'status' => $this->status->value,
                'blocked' => $this->status->blocked(),
                'ends_at' => $this->endsAt?->format(\DATE_ATOM),
                'features' => $this->plan->features(),
                'max_users' => $this->plan->maxUsers(),
                'max_products' => $this->plan->maxProducts(),
                'stripe_account_id' => $this->stripeAccountId,
                'spi_merchant_id' => $this->spiMerchantId,
                'paypal_merchant_id' => $this->paypalMerchantId,
                'version' => $this->subscriptionVersion,
            ],
        ];
    }
}
