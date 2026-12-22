<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

/** A shop's customer, known by phone number (E.164), with their social accounts and what they bought. */
final class Customer extends AggregateRoot
{
    private const SOCIAL_CHANNELS = ['facebook', 'instagram', 'whatsapp', 'tiktok'];

    /** @param array<string, string> $socials */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $phone,
        public readonly \DateTimeImmutable $createdAt,
        public string $name = '',
        public ?string $email = null,
        public ?string $country = null,
        public ?string $city = null,
        public array $socials = [],
        public ?string $notes = null,
        public WhatsAppConsent $consent = WhatsAppConsent::UNKNOWN,
        public ?\DateTimeImmutable $consentAt = null,
        public ?ConsentSource $consentSource = null,
        public int $ordersCount = 0,
        public ?Money $totalSpent = null,
        public ?\DateTimeImmutable $firstPurchaseAt = null,
        public ?\DateTimeImmutable $lastPurchaseAt = null,
        public int $version = 1,
    ) {
    }

    /** @param array<string, string|null> $socials */
    public static function create(string $shopId, string $phone, string $name, \DateTimeImmutable $now, ?string $email = null, array $socials = [], ?string $notes = null, ?string $country = null, ?string $city = null): self
    {
        $customer = new self(Ids::new(), $shopId, $phone, $now);
        $customer->setDetails($name, $email, $socials, $notes);
        $customer->setPlace($country, $city);
        $customer->changed(false);

        return $customer;
    }

    /**
     * Rebuilds a stored customer: no validation and no event.
     *
     * @param array<string, string> $socials
     */
    public static function restore(
        string $id,
        string $shopId,
        string $phone,
        \DateTimeImmutable $createdAt,
        string $name,
        ?string $email,
        ?string $country,
        ?string $city,
        array $socials,
        ?string $notes,
        WhatsAppConsent $consent,
        ?\DateTimeImmutable $consentAt,
        ?ConsentSource $consentSource,
        int $ordersCount,
        ?Money $totalSpent,
        ?\DateTimeImmutable $firstPurchaseAt,
        ?\DateTimeImmutable $lastPurchaseAt,
        int $version,
    ): self {
        return new self($id, $shopId, $phone, $createdAt, $name, $email, $country, $city, $socials, $notes, $consent, $consentAt, $consentSource, $ordersCount, $totalSpent, $firstPurchaseAt, $lastPurchaseAt, $version);
    }

    /** @param array<string, string|null> $socials */
    public function update(string $name, ?string $email, array $socials, ?string $notes): void
    {
        $this->setDetails($name, $email, $socials, $notes);
        $this->changed();
    }

    /** An order tells us more: a name if we had none, the social account it came from. Returns whether something changed. */
    public function learn(string $name, Channel $channel, ?string $handle): bool
    {
        $changed = false;
        $name = mb_substr(trim($name), 0, 120);
        if ($name !== '' && $this->name === '') {
            $this->name = $name;
            $changed = true;
        }
        $handle = self::cleanHandle($handle);
        if ($handle !== null && in_array($channel->value, self::SOCIAL_CHANNELS, true) && ($this->socials[$channel->value] ?? null) !== $handle) {
            $this->socials[$channel->value] = $handle;
            $changed = true;
        }
        if ($changed) {
            $this->changed();
        }

        return $changed;
    }

    /** Where the customer lives, from a delivery address or the payer's billing address: only filled when unknown. */
    public function learnPlace(?string $country, ?string $city): bool
    {
        $changed = $this->setPlace($country, $city);
        if ($changed) {
            $this->changed();
        }

        return $changed;
    }

    private function setPlace(?string $country, ?string $city): bool
    {
        $country = $country === null ? null : strtoupper(trim($country));
        $country = $country !== null && strlen($country) === 2 && ctype_alpha($country) ? $country : null;
        $city = $city === null ? null : mb_substr(trim($city), 0, 120);
        $changed = false;
        if ($country !== null && $this->country === null) {
            $this->country = $country;
            $changed = true;
        }
        if ($city !== null && $city !== '' && $this->city === null) {
            $this->city = $city;
            $changed = true;
        }

        return $changed;
    }

    /** The email given with an order, taken only when we had none and nobody else holds it. */
    public function learnEmail(?string $email, bool $taken): bool
    {
        if ($email === null || $this->email !== null || $taken) {
            return false;
        }
        $this->email = $email;
        $this->changed();

        return true;
    }

    public function canReceiveWhatsAppMarketing(): bool
    {
        return $this->consent === WhatsAppConsent::GRANTED;
    }

    /**
     * Yes: ticked on the payment page, answered on WhatsApp, or recorded by the shop. A customer who stopped
     * or declined is only brought back by their own act, not by a shop.
     */
    public function agreeWhatsApp(ConsentSource $source, \DateTimeImmutable $at): bool
    {
        if ($this->consent === WhatsAppConsent::GRANTED) {
            return false;
        }
        if ($source === ConsentSource::SHOP && in_array($this->consent, [WhatsAppConsent::DECLINED, WhatsAppConsent::WITHDRAWN], true)) {
            throw new ConsentRefused('the customer refused or stopped: they must opt in themselves');
        }
        [$this->consent, $this->consentAt, $this->consentSource] = [WhatsAppConsent::GRANTED, $at, $source];
        $this->changed();

        return true;
    }

    /** No, or STOP (any time): recorded, so nobody asks or messages them again. */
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

    public static function cleanHandle(?string $value): ?string
    {
        $text = trim((string) $value);
        if (str_starts_with($text, '@')) {
            $text = substr($text, 1);
        }
        $text = mb_substr($text, 0, 200);

        return $text === '' ? null : $text;
    }

    /** @param array<string, string|null> $socials */
    private function setDetails(string $name, ?string $email, array $socials, ?string $notes): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidValue('the customer needs a name (1 to 120 characters)', 'name');
        }
        $email = $email === null ? null : strtolower(trim($email));
        if ($email === '') {
            $email = null;
        }
        if ($email !== null && (mb_strlen($email) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new InvalidValue('invalid email address', 'email');
        }
        $clean = [];
        foreach ($socials as $channel => $handle) {
            if (!in_array($channel, self::SOCIAL_CHANNELS, true)) {
                throw new InvalidValue("{$channel} is not a social network", 'socials');
            }
            if (($cleaned = self::cleanHandle($handle)) !== null) {
                $clean[$channel] = $cleaned;
            }
        }
        $notes = $notes === null ? null : mb_substr(trim($notes), 0, 2000);
        [$this->name, $this->email, $this->socials, $this->notes] = [$name, $email, $clean, $notes === '' ? null : $notes];
    }

    private function changed(bool $bump = true): void
    {
        if ($bump) {
            ++$this->version;
        }
        $this->record(new CustomerChanged($this->id, $this->shopId, $this->phone, $this->name, $this->socials));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'phone' => $this->phone,
            'name' => $this->name,
            'email' => $this->email,
            'country' => $this->country,
            'city' => $this->city,
            'socials' => (object) $this->socials,
            'notes' => $this->notes,
            'whatsapp_consent' => ['state' => $this->consent->value, 'at' => $this->consentAt?->format(\DATE_ATOM), 'source' => $this->consentSource?->value],
            'orders_count' => $this->ordersCount,
            'total_spent' => $this->totalSpent?->toArray(),
            'first_purchase_at' => $this->firstPurchaseAt?->format(\DATE_ATOM),
            'last_purchase_at' => $this->lastPurchaseAt?->format(\DATE_ATOM),
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'version' => $this->version,
        ];
    }
}
