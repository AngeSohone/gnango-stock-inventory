<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Error\InvalidValue;
use PHPUnit\Framework\TestCase;

final class ShopTest extends TestCase
{
    public function testCreatingAShopRecordsAVersionedEvent(): void
    {
        $shop = Shop::create('  Boutique Awa ', 'XOF', new \DateTimeImmutable('2026-12-05'));
        self::assertSame('Boutique Awa', $shop->name);
        $events = $shop->pullEvents();
        self::assertCount(1, $events);
        self::assertSame('account.shop.created.v1', $events[0]->type());
        self::assertSame([], $shop->pullEvents(), 'events are pulled once');
    }

    public function testRefusesAShortNameAndAnUnknownCurrency(): void
    {
        $this->expectException(InvalidValue::class);
        Shop::create('A', 'XOF', new \DateTimeImmutable());
    }

    public function testUnknownCurrency(): void
    {
        $this->expectException(InvalidValue::class);
        Shop::create('Awa', 'ABC', new \DateTimeImmutable());
    }
}
