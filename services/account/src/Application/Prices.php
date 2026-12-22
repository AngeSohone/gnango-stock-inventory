<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\PlanSpec;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

final class Prices
{
    /** What `$months` of a plan cost in a currency. */
    public static function of(PlanSpec $spec, Currency $currency, int $months): Money
    {
        $monthly = $spec->price($currency) ?? throw new InvalidValue("no price for the {$spec->plan->value} plan in {$currency->value}", 'plan');

        return $monthly->times($months);
    }
}
