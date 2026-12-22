<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests;

use Gnango\Catalog\Application\ShopSettingsRepository;
use Gnango\Catalog\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Tests\ApiTestCase;

final class OnShopCreatedTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @return array<string, mixed> */
    private function envelope(string $id): array
    {
        return [
            'specversion' => '1.0', 'id' => $id, 'type' => 'account.shop.created.v1', 'source' => 'account',
            'subject' => self::SHOP, 'shopid' => self::SHOP,
            'data' => ['shop_id' => self::SHOP, 'name' => 'Boutique Awa', 'currency' => 'XOF'],
        ];
    }

    public function testTheHandlerIsFoundByItsAttributeAndKeepsTheShopCurrency(): void
    {
        $container = $this->kernel->getContainer();
        $handlers = $container->get(HandlerRegistry::class)->callables();
        self::assertArrayHasKey('account.shop.created.v1', $handlers);

        $handlers['account.shop.created.v1']($this->envelope('e1'));
        $handlers['account.shop.created.v1']($this->envelope('e1')); // redelivered: ignored by the inbox

        $settings = $container->get(ShopSettingsRepository::class)->get(self::SHOP);
        self::assertSame(['name' => 'Boutique Awa', 'currency' => 'XOF'], $settings);
    }
}
