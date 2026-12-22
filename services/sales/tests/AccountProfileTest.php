<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests;

use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Tests\ApiTestCase;
use Gnango\Sales\Application\ProfileRepository;
use Gnango\Sales\Kernel;

/** account owns the shop profile: sales keeps the newest announced state. */
final class AccountProfileTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @param array<string, mixed> $data */
    private function updated(int $version, array $data = []): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['account.shop.updated.v1']([
            'id' => 'evt-'.$version, 'type' => 'account.shop.updated.v1', 'source' => 'account', 'shopid' => self::SHOP, 'aggregateversion' => $version,
            'data' => $data + ['shop_id' => self::SHOP, 'name' => 'Boutique Awa', 'currency' => 'XOF', 'tax_rate' => '18.00', 'delivery_fee' => 0, 'free_delivery_from' => null, 'express_fee' => null, 'manual_payments' => []],
        ]);
    }

    private function profile(): \Gnango\Sales\Domain\ShopProfile
    {
        $profile = $this->kernel->getContainer()->get(ProfileRepository::class)->get(self::SHOP);
        self::assertNotNull($profile);

        return $profile;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->kernel->getContainer()->get(HandlerRegistry::class)->callables()['account.shop.created.v1'](['id' => 'evt-created', 'data' => ['shop_id' => self::SHOP, 'name' => 'Boutique', 'currency' => 'XOF']]);
    }

    public function testTheProfileAccountAnnouncesBecomesWhatSalesCharges(): void
    {
        $this->updated(2, ['name' => 'Awa Wax', 'tax_rate' => '19.25', 'delivery_fee' => 1500, 'free_delivery_from' => 50000, 'express_fee' => 3000, 'manual_payments' => ['paypal' => 'pay@example.com', 'bank' => ['holder' => 'Awa Diop', 'account' => 'DE89370400440532013000', 'bic' => 'COBADEFF', 'name' => 'Bank']]]);
        $profile = $this->profile();
        self::assertSame(['Awa Wax', 1925, 1500, 50000, 3000, 'pay@example.com', 2], [$profile->name, $profile->taxBp, $profile->deliveryFee, $profile->freeDeliveryFrom, $profile->expressFee, $profile->paypal, $profile->profileVersion]);
        self::assertSame(['holder' => 'Awa Diop', 'account' => 'DE89370400440532013000', 'bic' => 'COBADEFF'], $profile->bank);
        self::assertCount(2, $profile->manualMethods());

        [, $settings] = $this->call('GET', '/api/v1/settings', null, $this->as('owner', self::SHOP));
        self::assertSame([19.25, 1500], [$settings['tax_rate'], $settings['delivery_fee']]);
    }

    public function testALateEventIsIgnoredAndAnOptionOwnerRemovedDisappears(): void
    {
        $this->updated(3, ['delivery_fee' => 2000, 'manual_payments' => ['paypal' => 'pay@example.com']]);
        $this->updated(2, ['delivery_fee' => 999]);
        self::assertSame([2000, 3], [$this->profile()->deliveryFee, $this->profile()->profileVersion], 'version 2 arrived after version 3');

        $this->updated(4, ['delivery_fee' => 0, 'manual_payments' => []]);
        self::assertSame([0, null, null, 4], [$this->profile()->deliveryFee, $this->profile()->paypal, $this->profile()->bank, $this->profile()->profileVersion]);
    }

    public function testTheBillingStateSurvivesAProfileUpdate(): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['account.subscription.changed.v1'](['id' => 'evt-billing', 'aggregateversion' => 5, 'data' => ['shop_id' => self::SHOP, 'status' => 'active', 'features' => ['analytics'], 'stripe_account_id' => 'acct_1']]);
        $this->updated(2, ['name' => 'Renamed']);
        $profile = $this->profile();
        self::assertSame(['Renamed', 'acct_1', 5, true], [$profile->name, $profile->stripeAccountId, $profile->subscriptionVersion, $profile->allows('analytics')]);
    }
}
