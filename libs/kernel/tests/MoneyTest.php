<?php

declare(strict_types=1);

namespace Gnango\Kernel\Tests;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Money\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testAddsSameCurrency(): void
    {
        $sum = Money::of(1500, 'XOF')->plus(Money::of(500, 'XOF'));
        self::assertSame(['amount' => 2000, 'currency' => 'XOF'], $sum->toArray());
    }

    public function testRefusesMixedCurrenciesNegativeAmountsAndUnknownCurrencies(): void
    {
        $this->expectException(InvalidValue::class);
        Money::of(1, 'XOF')->plus(Money::of(1, 'EUR'));
    }

    public function testNegativeAmount(): void
    {
        $this->expectException(InvalidValue::class);
        Money::of(-1, 'EUR');
    }

    public function testUnknownCurrency(): void
    {
        $this->expectException(InvalidValue::class);
        Money::of(1, 'ABC');
    }
}
