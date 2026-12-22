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

    /** Every feature a plan can include. */
    public const FEATURES = ['social.share', 'social.facebook', 'social.whatsapp', 'social.tiktok', 'payments.spi', 'payments.stripe', 'analytics'];

    /** What the code ships; an administrator's changes (plan_settings) replace it. */
    public function defaults(): PlanSpec
    {
        $social = ['social.share', 'social.facebook', 'social.whatsapp'];
        $payments = ['payments.spi', 'payments.stripe'];

        return match ($this) {
            // the demo offers every social network, to try them all
            self::STARTER => new PlanSpec($this, [...$social, 'social.tiktok', ...$payments], 2, 200),
            self::STANDARD => new PlanSpec($this, [...$social, ...$payments], 5, null, ['XOF' => 15000, 'EUR' => 2490, 'USD' => 2790]),
            self::BUSINESS => new PlanSpec($this, [...$social, 'social.tiktok', ...$payments, 'analytics'], null, null, ['XOF' => 35000, 'EUR' => 5490, 'USD' => 5990]),
        };
    }
}
