<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

/** A shop's customer, known by phone number (E.164), with their social accounts and what they bought. The repository adds one to the version when it saves. */
final class Customer extends AggregateRoot
{
    public const NAME_MAX = 120;
    public const HANDLE_MAX = 200;
    public const NOTES_MAX = 2000;
    private const PERSON_NAMESPACE = '6f1d3a52-6c0e-4d8b-9a37-2b0d1c9e5a10';

    /** @param array<string, string> $socials */
    public function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $phone,
        public string $name,
        public readonly \DateTimeImmutable $createdAt,
        public ?string $email = null,
        public ?string $country = null,
        public ?string $city = null,
        public array $socials = [],
        public WhatsAppConsent $consent = WhatsAppConsent::UNKNOWN,
        public ?\DateTimeImmutable $consentAt = null,
        public ?ConsentSource $consentSource = null,
        public ?string $notes = null,
        public int $ordersCount = 0,
        public ?Money $totalSpent = null,
        public ?\DateTimeImmutable $firstPurchaseAt = null,
        public ?\DateTimeImmutable $lastPurchaseAt = null,
        public int $version = 1,
    ) {
    }

    /** @param array<string, string|null> $socials */
    public static function create(string $shopId, string $phone, string $name, \DateTimeImmutable $now, ?string $email = null, array $socials = [], ?string $notes = null): self
    {
        $customer = new self(Ids::new(), $shopId, $phone, '', $now);
        $customer->set($name, $email, $socials, $notes);
        $customer->changed();

        return $customer;
    }

    /** The same person across shops: each shop keeps its own record, and this key (from the phone number) lets administrators see they are one. Shops never see it. */
    public function personId(): string
    {
        return Ids::derive(self::PERSON_NAMESPACE, $this->phone);
    }

    /** @param array<string, string|null> $socials */
    public function update(string $name, ?string $email, array $socials, ?string $notes): void
    {
        $this->set($name, $email, $socials, $notes);
        $this->changed();
    }

    /** An order tells us more: a name if we had none, the social account it came from. Returns whether something changed. */
    public function learn(string $name, Channel $channel, ?string $handle): bool
    {
        $changed = false;
        $name = mb_substr(trim($name), 0, self::NAME_MAX);
        if ($name !== '' && $this->name === '') {
            $this->name = $name;
            $changed = true;
        }
        $handle = self::cleanHandle($handle);
        if ($handle !== null && $channel->social() && ($this->socials[$channel->value] ?? null) !== $handle) {
            $this->socials[$channel->value] = $handle;
            $changed = true;
        }
        if ($changed) {
            $this->changed();
        }

        return $changed;
    }

    /**
     * The payment (or the delivery address) tells us who they are: fills what we do not know yet and never overwrites what the shop or
     * the customer typed. An email another customer already holds is not taken (one customer, one email).
     */
    public function learnPayer(PayerInfo $payer, bool $emailTaken = false): bool
    {
        $changed = false;
        if ($payer->name !== null && $this->name === '') {
            [$this->name, $changed] = [mb_substr($payer->name, 0, self::NAME_MAX), true];
        }
        if ($payer->email !== null && $this->email === null && !$emailTaken) {
            [$this->email, $changed] = [$payer->email, true];
        }
        if ($payer->country !== null && $this->country === null) {
            [$this->country, $changed] = [$payer->country, true];
        }
        if ($payer->city !== null && $this->city === null) {
            [$this->city, $changed] = [$payer->city, true];
        }
        if ($changed) {
            $this->changed();
        }

        return $changed;
    }

    public function canReceiveWhatsAppMarketing(): bool
    {
        return $this->consent === WhatsAppConsent::GRANTED;
    }

    /** Only once, and never after a refusal or a STOP. */
    public function canBeAskedForWhatsApp(): bool
    {
        return $this->consent === WhatsAppConsent::UNKNOWN || $this->consent === WhatsAppConsent::REQUESTED;
    }

    public function requestWhatsAppConsent(\DateTimeImmutable $at): void
    {
        if (!$this->canBeAskedForWhatsApp()) {
            throw new SalesError('this customer cannot be asked again', 'CONSENT_NOT_ASKABLE', ['state' => $this->consent->value]);
        }
        [$this->consent, $this->consentAt, $this->consentSource] = [WhatsAppConsent::REQUESTED, $at, null];
        $this->changed();
    }

    /**
     * Yes: ticked on the payment page, answered on WhatsApp, or recorded by the shop. A customer who stopped or declined is only
     * brought back by their own act (checkout or reply), not by a shop.
     */
    public function agreeWhatsApp(ConsentSource $source, \DateTimeImmutable $at): bool
    {
        if ($this->consent === WhatsAppConsent::GRANTED) {
            return false;
        }
        if ($source === ConsentSource::SHOP && ($this->consent === WhatsAppConsent::DECLINED || $this->consent === WhatsAppConsent::WITHDRAWN)) {
            throw new SalesError('the customer refused or stopped: they must opt in themselves', 'CONSENT_REFUSED');
        }
        [$this->consent, $this->consentAt, $this->consentSource] = [WhatsAppConsent::GRANTED, $at, $source];
        $this->changed();

        return true;
    }

    /** No (to the opt-in message) or STOP (any time): recorded, so nobody asks or messages them again. */
    public function refuseWhatsApp(\DateTimeImmutable $at, bool $stop = false): bool
    {
        $target = $stop || $this->canReceiveWhatsAppMarketing() ? WhatsAppConsent::WITHDRAWN : WhatsAppConsent::DECLINED;
        if ($this->consent === WhatsAppConsent::WITHDRAWN || $this->consent === $target) {
            return false;
        }
        [$this->consent, $this->consentAt, $this->consentSource] = [$target, $at, ConsentSource::REPLY];
        $this->changed();

        return true;
    }

    public function recordPurchase(Money $total, \DateTimeImmutable $at): void
    {
        ++$this->ordersCount;
        $this->totalSpent = $this->totalSpent !== null && $this->totalSpent->currency === $total->currency ? $this->totalSpent->plus($total) : $total;
        $this->firstPurchaseAt ??= $at;
        $this->lastPurchaseAt = $at;
    }

    /** `@awa.k ` -> `awa.k`; empty -> null. */
    public static function cleanHandle(?string $value): ?string
    {
        $text = trim((string) $value);
        if (str_starts_with($text, '@')) {
            $text = substr($text, 1);
        }
        $text = mb_substr($text, 0, self::HANDLE_MAX);

        return $text === '' ? null : $text;
    }

    /** @param array<string, string|null> $socials */
    private function set(string $name, ?string $email, array $socials, ?string $notes): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw SalesError::field('the customer needs a name (1 to 120 characters)', 'INVALID_NAME', 'name');
        }
        $email = trim((string) $email);
        if ($email !== '' && (!str_contains($email, '@') || mb_strlen($email) > 200)) {
            throw SalesError::field('invalid email address', 'INVALID_EMAIL', 'email');
        }
        $clean = [];
        foreach ($socials as $channel => $handle) {
            $known = Channel::tryFrom((string) $channel);
            if ($known === null || !$known->social()) {
                throw SalesError::field("{$channel} is not a social network", 'INVALID_SOCIAL_CHANNEL', 'socials');
            }
            if (($cleaned = self::cleanHandle($handle)) !== null) {
                $clean[$known->value] = $cleaned;
            }
        }
        $notes = mb_substr(trim((string) $notes), 0, self::NOTES_MAX);
        [$this->name, $this->email, $this->socials, $this->notes] = [$name, $email === '' ? null : strtolower($email), $clean, $notes === '' ? null : $notes];
    }

    private function changed(): void
    {
        $this->record(new SalesEvent(SalesEvent::CUSTOMER_CHANGED, $this->id, $this->shopId, [
            'phone' => $this->phone, 'name' => $this->name, 'socials' => (object) $this->socials,
        ], $this->version + 1));
    }
}
