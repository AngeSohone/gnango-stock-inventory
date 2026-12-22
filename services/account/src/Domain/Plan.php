<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;

/** The offer: a free demo (Starter), Standard and Business. Features and limits ship here; they are what the other services enforce. */
enum Plan: string
{
    case STARTER = 'starter'; // free demo
    case STANDARD = 'standard';
    case BUSINESS = 'business';

    public const TRIAL_DAYS = 30;

    public static function parse(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidValue('plan must be starter, standard or business', 'plan');
    }

    /** @return list<string> */
    public function features(): array
    {
        $social = ['social.share', 'social.facebook', 'social.whatsapp'];
        $payments = ['payments.spi', 'payments.stripe'];

        return match ($this) {
            self::STARTER => [...$social, 'social.tiktok', ...$payments], // the demo offers every social network, to try them all
            self::STANDARD => [...$social, ...$payments],
            self::BUSINESS => [...$social, 'social.tiktok', ...$payments, 'analytics'],
        };
    }

    public function maxUsers(): ?int
    {
        return match ($this) {
            self::STARTER => 2,
            self::STANDARD => 5,
            self::BUSINESS => null,
        };
    }

    public function maxProducts(): ?int
    {
        return $this === self::STARTER ? 200 : null;
    }
}
