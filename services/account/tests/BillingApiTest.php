<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Tests\ApiTestCase;

final class BillingApiTest extends ApiTestCase
{
    private const OWNER = '0192e3a0-0000-7000-8000-0000000000a1';
    private const VENDOR = '0192e3a0-0000-7000-8000-0000000000a2';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @return array<string, mixed> a shop in the UEMOA opened by its owner */
    private function open(string $name = 'Boutique Awa', string $country = 'SN'): array
    {
        [, $shop] = $this->call('POST', '/api/v1/shops', ['name' => $name, 'country' => $country], ['X-Gnango-User-Id' => self::OWNER, 'X-Gnango-User-Email' => 'awa@example.com', 'X-Gnango-Email-Verified' => 'true']);

        return $shop;
    }

    /** @return array<string, string> */
    private function owner(string $shop): array
    {
        return $this->as('owner', $shop, self::OWNER);
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function pay(string $shop, array $body = ['plan' => 'standard', 'months' => 12]): array
    {
        [$status, $payment] = $this->call('POST', '/api/v1/shop/billing/payments', $body, $this->owner($shop));
        self::assertSame(201, $status, json_encode($payment));

        return $payment;
    }

    public function testTheOwnerSeesThePlanItsPricesInTheShopsCurrencyAndNoPaymentYet(): void
    {
        $shop = $this->open();
        [$status, $sub] = $this->call('GET', '/api/v1/shop/subscription', null, $this->owner($shop['id']));
        self::assertSame([200, 'starter', 'trial', false, 'spi', 2, 200], [$status, $sub['plan'], $sub['status'], $sub['blocked'], $sub['payout_provider'], $sub['max_users'], $sub['max_products']]);
        self::assertNull($sub['period_end']);
        self::assertNotNull($sub['trial_ends_at']);

        [, $billing] = $this->call('GET', '/api/v1/shop/billing', null, $this->owner($shop['id']));
        self::assertSame(['spi', true], [$billing['method'], $billing['online']]);
        self::assertSame([['plan' => 'standard', 'monthly' => ['amount' => 15000, 'currency' => 'XOF']], ['plan' => 'business', 'monthly' => ['amount' => 35000, 'currency' => 'XOF']]], $billing['prices']);
        self::assertSame([], $billing['payments']);

        $other = $this->open('Boutique France', 'FR');
        [, $eu] = $this->call('GET', '/api/v1/shop/billing', null, $this->owner($other['id']));
        self::assertSame(['stripe', 2490], [$eu['method'], $eu['prices'][0]['monthly']['amount']]);
    }

    public function testOnlyTheOwnerHandlesBilling(): void
    {
        $shop = $this->open();
        $vendor = $this->as('vendor', $shop['id'], self::VENDOR);
        foreach ([['GET', '/api/v1/shop/billing', null], ['POST', '/api/v1/shop/billing/payments', ['plan' => 'standard', 'months' => 1]]] as [$method, $uri, $body]) {
            [$status, $error] = $this->call($method, $uri, $body, $vendor);
            self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']], $uri);
        }
        [$status] = $this->call('GET', '/api/v1/shop/subscription', null, $vendor);
        self::assertSame(200, $status, 'a vendor may read the plan');
    }

    public function testPayingOnlineExtendsThePlanAndReopensTheShopOnce(): void
    {
        $shop = $this->open();
        $payment = $this->pay($shop['id']);
        self::assertSame(['pending', 'standard', 12, ['amount' => 180000, 'currency' => 'XOF'], 'spi'], [$payment['status'], $payment['plan'], $payment['months'], $payment['amount'], $payment['method']]);
        self::assertStringStartsWith('http://localhost:5173/billing/sandbox/', $payment['checkout_url']);

        [$status, $paid] = $this->call('POST', '/api/v1/shop/billing/sandbox/'.$payment['id'], ['paid' => true], $this->owner($shop['id']));
        self::assertSame([200, 'paid'], [$status, $paid['status']]);
        self::assertNull($paid['checkout_url']);
        [, $sub] = $this->call('GET', '/api/v1/shop/subscription', null, $this->owner($shop['id']));
        self::assertSame(['standard', 'active', 5], [$sub['plan'], $sub['status'], $sub['max_users']]);
        self::assertNotNull($sub['period_end']);
        self::assertNull($sub['trial_ends_at']);
        $before = $sub['period_end'];

        $types = array_map(static fn ($e): string => $e->type(), $this->events()->published());
        self::assertSame(['account.subscription.paid.v1', 'account.subscription.changed.v1'], array_slice($types, -2));
        $count = count($types);
        [$status] = $this->call('POST', '/api/v1/shop/billing/sandbox/'.$payment['id'], ['paid' => true], $this->owner($shop['id']));
        self::assertSame(200, $status);
        self::assertCount($count, $this->events()->published(), 'the second confirmation changes and announces nothing');
        [, $sub] = $this->call('GET', '/api/v1/shop/subscription', null, $this->owner($shop['id']));
        self::assertSame($before, $sub['period_end']);

        [, $billing] = $this->call('GET', '/api/v1/shop/billing', null, $this->owner($shop['id']));
        self::assertSame(['paid'], array_column($billing['payments'], 'status'));
    }

    public function testAFailedPaymentChangesNothingAndCannotBeConfirmedLater(): void
    {
        $shop = $this->open();
        $payment = $this->pay($shop['id'], ['plan' => 'business', 'months' => 1]);
        [$status, $failed] = $this->call('POST', '/api/v1/shop/billing/sandbox/'.$payment['id'], ['paid' => false], $this->owner($shop['id']));
        self::assertSame([200, 'failed'], [$status, $failed['status']]);
        [, $sub] = $this->call('GET', '/api/v1/shop/subscription', null, $this->owner($shop['id']));
        self::assertSame('starter', $sub['plan']);
        [$status, $error] = $this->call('POST', '/api/v1/shop/billing/sandbox/'.$payment['id'], ['paid' => true], $this->owner($shop['id']));
        self::assertSame([422, 'PAYMENT_FAILED'], [$status, $error['code']]);
    }

    public function testThePaymentIsValidatedAndAnotherShopsPaymentIsNotFound(): void
    {
        $shop = $this->open();
        foreach ([['plan' => 'starter', 'months' => 1], ['plan' => 'standard', 'months' => 0], ['plan' => 'standard', 'months' => 25], ['plan' => 'gold', 'months' => 1], ['plan' => 'standard', 'months' => '3']] as $body) {
            [$status, $error] = $this->call('POST', '/api/v1/shop/billing/payments', $body, $this->owner($shop['id']));
            self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']], json_encode($body));
        }
        $payment = $this->pay($shop['id']);
        [, $other] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique B', 'country' => 'SN'], ['X-Gnango-User-Id' => self::VENDOR, 'X-Gnango-User-Email' => 'b@example.com', 'X-Gnango-Email-Verified' => 'true']);
        [$status] = $this->call('POST', '/api/v1/shop/billing/sandbox/'.$payment['id'], ['paid' => true], $this->as('owner', $other['id'], self::VENDOR));
        self::assertSame(404, $status);
    }

    public function testAnAdministratorEditsAPlanAndShopsThenSeeTheNewPrice(): void
    {
        $shop = $this->open();
        [$status, $plans] = $this->call('GET', '/api/v1/admin/plans', null, $this->as('admin'));
        self::assertSame([200, ['starter', 'standard', 'business']], [$status, array_column($plans, 'plan')]);
        self::assertSame(30, $plans[0]['trial_days']);

        $edit = ['features' => ['social.share', 'analytics'], 'max_users' => 8, 'max_products' => 1000, 'prices' => [['amount' => 20000, 'currency' => 'XOF'], ['amount' => 3000, 'currency' => 'EUR']]];
        [$status] = $this->call('PUT', '/api/v1/admin/plans/standard', $edit, $this->owner($shop['id']));
        self::assertSame(403, $status);
        [$status, $standard] = $this->call('PUT', '/api/v1/admin/plans/standard', $edit, $this->as('admin'));
        self::assertSame([200, ['social.share', 'analytics'], 8], [$status, $standard['features'], $standard['max_users']]);

        [, $billing] = $this->call('GET', '/api/v1/shop/billing', null, $this->owner($shop['id']));
        self::assertSame(20000, $billing['prices'][0]['monthly']['amount']);
        $payment = $this->pay($shop['id'], ['plan' => 'standard', 'months' => 2]);
        self::assertSame(40000, $payment['amount']['amount']);
        $this->call('POST', '/api/v1/shop/billing/sandbox/'.$payment['id'], ['paid' => true], $this->owner($shop['id']));
        [, $sub] = $this->call('GET', '/api/v1/shop/subscription', null, $this->owner($shop['id']));
        self::assertSame([['social.share', 'analytics'], 8, 1000], [$sub['features'], $sub['max_users'], $sub['max_products']], 'the shop gets the plan as edited');
        $changed = array_values(array_filter($this->events()->published(), static fn ($e): bool => $e->type() === 'account.subscription.changed.v1'));
        self::assertSame(['social.share', 'analytics'], end($changed)->data()['features']);
    }

    public function testAPlanEditIsValidated(): void
    {
        foreach ([
            ['standard', ['features' => ['teleport'], 'prices' => [['amount' => 1, 'currency' => 'XOF']]]],
            ['standard', ['features' => [], 'prices' => []]],
            ['standard', ['features' => [], 'max_users' => 0, 'prices' => [['amount' => 1, 'currency' => 'XOF']]]],
            ['standard', ['features' => [], 'prices' => [['amount' => 0, 'currency' => 'XOF']]]],
            ['standard', ['features' => [], 'prices' => [['amount' => 5, 'currency' => 'GBP']]]],
            ['starter', ['features' => [], 'prices' => [['amount' => 5, 'currency' => 'XOF']]]],
            ['gold', ['features' => []]],
        ] as [$plan, $body]) {
            [$status, $error] = $this->call('PUT', '/api/v1/admin/plans/'.$plan, $body, $this->as('admin'));
            self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']], $plan.json_encode($body));
        }
        [$status, $starter] = $this->call('PUT', '/api/v1/admin/plans/starter', ['features' => ['social.share'], 'max_users' => null, 'max_products' => 50], $this->as('admin'));
        self::assertSame([200, null, 50], [$status, $starter['max_users'], $starter['max_products']]);
    }

    public function testAnAdministratorSuspendsAndLiftsAndAPaymentLiftsANonPaymentSuspension(): void
    {
        $shop = $this->open();
        $url = '/api/v1/admin/shops/'.$shop['id'].'/suspension';
        [$status] = $this->call('POST', $url, ['reason' => 'other'], $this->owner($shop['id']));
        self::assertSame(403, $status);
        [$status, $error] = $this->call('POST', $url, ['reason' => 'because'], $this->as('admin'));
        self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']]);

        [$status, $suspended] = $this->call('POST', $url, ['reason' => 'non_payment', 'note' => 'Facture de novembre'], $this->as('admin'));
        self::assertSame([200, 'suspended', true, 'non_payment', 'Facture de novembre'], [$status, $suspended['subscription']['status'], $suspended['subscription']['blocked'], $suspended['subscription']['suspension']['reason'], $suspended['subscription']['suspension']['note']]);
        [, $decision] = $this->call('GET', '/api/v1/authz', null, ['X-Gnango-User-Id' => self::OWNER, 'X-Shop-Id' => $shop['id']]);
        self::assertTrue($decision['blocked']);

        [$status, $recorded] = $this->call('POST', '/api/v1/admin/shops/'.$shop['id'].'/payments', ['plan' => 'standard', 'months' => 3, 'method' => 'mobile_money', 'reference' => 'OM-88213'], $this->as('admin'));
        self::assertSame([201, 'active', null, 'standard'], [$status, $recorded['subscription']['status'], $recorded['subscription']['suspension'], $recorded['subscription']['plan']]);
        [, $list] = $this->call('GET', '/api/v1/admin/shops/'.$shop['id'].'/payments', null, $this->as('admin'));
        self::assertSame([['paid', 'mobile_money', 'OM-88213', 45000]], array_map(static fn (array $p): array => [$p['status'], $p['method'], $p['reference'], $p['amount']['amount']], $list), 'priced from the plan');

        $this->call('POST', $url, ['reason' => 'other'], $this->as('admin'));
        $this->call('POST', '/api/v1/admin/shops/'.$shop['id'].'/payments', ['plan' => 'standard', 'months' => 1, 'method' => 'cash'], $this->as('admin'));
        [, $still] = $this->call('GET', '/api/v1/shop/subscription', null, $this->owner($shop['id']));
        self::assertSame('suspended', $still['status'], 'a payment does not lift a suspension for another reason');
        [$status, $lifted] = $this->call('DELETE', $url, null, $this->as('admin'));
        self::assertSame([200, 'active'], [$status, $lifted['subscription']['status']]);
        $types = array_map(static fn ($e): string => $e->type(), $this->events()->published());
        self::assertContains('account.shop.suspended.v1', $types);
        self::assertContains('account.shop.reinstated.v1', $types);
    }

    public function testARecordedPaymentIsValidated(): void
    {
        $shop = $this->open();
        $url = '/api/v1/admin/shops/'.$shop['id'].'/payments';
        foreach ([
            ['plan' => 'starter', 'months' => 1, 'method' => 'cash'],
            ['plan' => 'standard', 'months' => 30, 'method' => 'cash'],
            ['plan' => 'standard', 'months' => 1, 'method' => 'barter'],
            ['plan' => 'standard', 'months' => 1, 'method' => 'cash', 'amount' => ['amount' => 100, 'currency' => 'EUR']],
            ['plan' => 'standard', 'months' => 1, 'method' => 'cash', 'amount' => ['amount' => 0, 'currency' => 'XOF']],
        ] as $body) {
            [$status, $error] = $this->call('POST', $url, $body, $this->as('admin'));
            self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']], json_encode($body));
        }
        [$status] = $this->call('POST', '/api/v1/admin/shops/0192e3a0-0000-7000-8000-0000000000ff/payments', ['plan' => 'standard', 'months' => 1, 'method' => 'cash'], $this->as('admin'));
        self::assertSame(404, $status);
        [$status, $shopAfter] = $this->call('POST', $url, ['plan' => 'business', 'months' => 1, 'method' => 'bank_transfer', 'amount' => ['amount' => 30000, 'currency' => 'XOF']], $this->as('admin'));
        self::assertSame([201, 'business'], [$status, $shopAfter['subscription']['plan']]);
    }

    public function testTheEarningsSplitTheVatPerCountryAndExportToCsv(): void
    {
        $senegal = $this->open();
        $france = $this->open('Boutique France', 'FR');
        $admin = $this->as('admin');
        $this->call('POST', '/api/v1/admin/shops/'.$senegal['id'].'/payments', ['plan' => 'standard', 'months' => 1, 'method' => 'cash'], $admin);
        $this->call('POST', '/api/v1/admin/shops/'.$senegal['id'].'/payments', ['plan' => 'business', 'months' => 1, 'method' => 'mobile_money', 'reference' => 'OM-1'], $admin);
        $this->call('POST', '/api/v1/admin/shops/'.$france['id'].'/payments', ['plan' => 'standard', 'months' => 12, 'method' => 'bank_transfer'], $admin);

        [$status, $report] = $this->call('GET', '/api/v1/admin/earnings', null, $admin);
        self::assertSame(200, $status);
        self::assertSame([['EUR', 'FR', '20.00', 1, 29880, 4980, 24900], ['XOF', 'SN', '18.00', 2, 50000, 7627, 42373]], array_map(static fn (array $t): array => [$t['currency'], $t['country'], $t['vat_rate'], $t['payments'], $t['gross'], $t['vat'], $t['net']], $report['totals']), 'XOF: 15000 -> 2288 and 35000 -> 5339');
        self::assertCount(3, $report['lines']);

        [, $onlyFrance] = $this->call('GET', '/api/v1/admin/earnings?country=fr', null, $admin);
        self::assertCount(1, $onlyFrance['lines']);
        [, $future] = $this->call('GET', '/api/v1/admin/earnings?start=2099-01-01&end=2099-12-31', null, $admin);
        self::assertSame([], $future['lines']);
        [$status] = $this->call('GET', '/api/v1/admin/earnings?start=yesterday', null, $admin);
        self::assertSame(422, $status);
        [$status] = $this->call('GET', '/api/v1/admin/earnings', null, $this->owner($senegal['id']));
        self::assertSame(403, $status);

        $response = $this->kernel->handle(\Symfony\Component\HttpFoundation\Request::create('/api/v1/admin/earnings?format=csv', 'GET', [], [], [], ['HTTP_X_GNANGO_USER_ID' => self::OWNER, 'HTTP_X_GNANGO_ROLE' => 'admin']));
        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment; filename="gnango-earnings-', (string) $response->headers->get('Content-Disposition'));
        $rows = array_map(static fn (string $l): array => str_getcsv($l, escape: ''), explode("\n", trim((string) $response->getContent())));
        self::assertSame(['date', 'country', 'shop', 'plan', 'months', 'method', 'reference', 'currency', 'gross', 'vat', 'net'], $rows[0]);
        self::assertCount(4, $rows);
        self::assertContains(['FR', 'Boutique France', 'standard', '12', 'bank_transfer', '', 'EUR', '298.80', '49.80', '249.00'], array_map(static fn (array $r): array => array_slice($r, 1), $rows));
    }

    public function testASubscriptionSetByTheAdministratorCanSwitchFeaturesForOneShop(): void
    {
        $shop = $this->open();
        $url = '/api/v1/shops/'.$shop['id'].'/subscription';
        [$status, $body] = $this->call('PUT', $url, ['plan' => 'standard', 'status' => 'active', 'ends_at' => '2099-01-01T00:00:00+00:00', 'period_start' => '2098-01-01T00:00:00+00:00', 'overrides' => ['analytics' => true, 'social.whatsapp' => false]], $this->as('admin'));
        self::assertSame(200, $status, json_encode($body));
        self::assertContains('analytics', $body['subscription']['features']);
        self::assertNotContains('social.whatsapp', $body['subscription']['features']);
        self::assertSame(['analytics' => true, 'social.whatsapp' => false], $body['subscription']['overrides']);
        [$status] = $this->call('PUT', $url, ['plan' => 'standard', 'status' => 'active', 'overrides' => ['teleport' => true]], $this->as('admin'));
        self::assertSame(422, $status);
        [$status] = $this->call('PUT', $url, ['plan' => 'standard', 'status' => 'active', 'overrides' => ['analytics' => 'yes']], $this->as('admin'));
        self::assertSame(422, $status);
    }
}
