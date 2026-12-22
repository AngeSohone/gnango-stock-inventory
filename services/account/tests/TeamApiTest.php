<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Tests\ApiTestCase;

final class TeamApiTest extends ApiTestCase
{
    private const OWNER = '0192e3a0-0000-7000-8000-0000000000a1';
    private const VENDOR = '0192e3a0-0000-7000-8000-0000000000a2';
    private const STRANGER = '0192e3a0-0000-7000-8000-0000000000a3';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @return array<string, string> a signed-in user the gateway knows by email, without a shop */
    private function user(string $id, string $email, bool $verified = true): array
    {
        return ['X-Gnango-User-Id' => $id, 'X-Gnango-User-Email' => $email, 'X-Gnango-Email-Verified' => $verified ? 'true' : 'false', 'X-Gnango-User-Name' => 'Awa D'];
    }

    /** The owner opens their own shop (self-service is on in the tests). @return array<string, mixed> */
    private function open(string $name = 'Boutique Awa', string $country = 'SN'): array
    {
        [$status, $shop] = $this->call('POST', '/api/v1/shops', ['name' => $name, 'country' => $country], $this->user(self::OWNER, 'awa@example.com'));
        self::assertSame(201, $status, json_encode($shop));

        return $shop;
    }

    /** @return array<string, string> */
    private function owner(string $shop): array
    {
        return $this->as('owner', $shop, self::OWNER);
    }

    public function testAUserOpensTheirOwnShopAndBecomesItsOwner(): void
    {
        $shop = $this->open();
        self::assertSame(['boutique-awa', 'SN', 'uemoa', 'XOF', '18.00', 1], [$shop['slug'], $shop['country'], $shop['market'], $shop['currency'], $shop['tax_rate'], $shop['version']]);
        self::assertSame(['account.shop.created.v1', 'account.member.added.v1', 'account.subscription.changed.v1'], array_map(static fn ($e): string => $e->type(), $this->events()->published()));

        [, $me] = $this->call('GET', '/api/v1/me', null, $this->user(self::OWNER, 'Awa@Example.com'));
        self::assertSame(['awa@example.com', 'Awa D', false], [$me['email'], $me['name'], $me['is_admin']]);
        self::assertSame([['shop_id' => $shop['id'], 'name' => 'Boutique Awa', 'role' => 'owner', 'market' => 'uemoa', 'currency' => 'XOF']], $me['shops']);
        [, $stranger] = $this->call('GET', '/api/v1/me', null, $this->user(self::STRANGER, 'x@example.com'));
        self::assertSame([], $stranger['shops']);
    }

    public function testTheAddressIsDerivedAndUniqueAcrossShops(): void
    {
        $first = $this->open('Awa Wax');
        [, $second] = $this->call('POST', '/api/v1/shops', ['name' => 'Awa Wax', 'country' => 'SN'], $this->user(self::VENDOR, 'moussa@example.com'));
        self::assertSame(['awa-wax', 'awa-wax-2'], [$first['slug'], $second['slug']]);

        [$status, $error] = $this->call('PATCH', '/api/v1/shop', ['slug' => 'awa-wax-2'], $this->owner($first['id']) + ['If-Match' => '"1"']);
        self::assertSame([409, 'SLUG_TAKEN'], [$status, $error['code']]);
    }

    public function testSelfServiceNeedsAVerifiedEmail(): void
    {
        [$status, $error] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'country' => 'SN'], $this->user(self::OWNER, 'awa@example.com', false));
        self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']]);
    }

    public function testAnAdministratorOpensAShopForAnOwnerToBeInvited(): void
    {
        [$status, $shop] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'country' => 'FR', 'currency' => 'EUR', 'product_types' => ['food', 'shoes']], $this->as('admin'));
        self::assertSame([201, 'EUR', ['shoes', 'food']], [$status, $shop['currency'], $shop['product_types']]);
        [, $team] = $this->call('GET', '/api/v1/members', null, $this->owner($shop['id']));
        self::assertSame([], $team);
    }

    public function testTheOwnerReadsAndEditsTheProfileWithIfMatch(): void
    {
        $shop = $this->open();
        $owner = $this->owner($shop['id']);
        [$status, $read] = $this->call('GET', '/api/v1/shop', null, $owner);
        self::assertSame([200, '"1"'], [$status, $this->responseHeaders['etag']]);

        [$status, $error] = $this->call('PATCH', '/api/v1/shop', ['tax_rate' => 20], $owner);
        self::assertSame([428, 'PRECONDITION_REQUIRED'], [$status, $error['code']]);

        $body = ['tax_rate' => '18.5', 'delivery_fee' => 1500, 'free_delivery_from' => 50000, 'express_fee' => 3000, 'languages' => ['fr'], 'paypal' => 'pay@example.com', 'bank' => ['holder' => 'Awa Diop', 'account' => 'DE89 3704 0044 0532 0130 00'], 'logo' => 'https://cdn.example.com/awa.png'];
        [$status, $patched] = $this->call('PATCH', '/api/v1/shop', $body, $owner + ['If-Match' => '"1"']);
        self::assertSame(200, $status, json_encode($patched));
        self::assertSame(['18.50', 1500, 2, '"2"', 'pay@example.com'], [$patched['tax_rate'], $patched['delivery_fee'], $patched['version'], $this->responseHeaders['etag'], $patched['paypal']]);
        self::assertSame('DE89370400440532013000', $patched['bank']['account']);
        $updated = array_values(array_filter($this->events()->published(), static fn ($e): bool => $e->type() === 'account.shop.updated.v1'));
        self::assertCount(1, $updated);
        self::assertSame([2, 1500, 'pay@example.com'], [$updated[0]->aggregateVersion(), $updated[0]->data()['delivery_fee'], $updated[0]->data()['manual_payments']['paypal']]);

        [$status, $error] = $this->call('PATCH', '/api/v1/shop', ['tax_rate' => 20], $owner + ['If-Match' => '"1"']);
        self::assertSame([409, 'VERSION_CONFLICT'], [$status, $error['code']], 'a stale form is refused');
        [$status, $cleared] = $this->call('PATCH', '/api/v1/shop', ['clear_free_delivery' => true, 'clear_bank' => true, 'clear_paypal' => true], $owner + ['If-Match' => '2']);
        self::assertSame([200, null, null, null], [$status, $cleared['free_delivery_from'], $cleared['bank'], $cleared['paypal']]);
        self::assertSame('SN', $read['country']);
    }

    public function testProfileValidationIsStable(): void
    {
        $shop = $this->open();
        $headers = $this->owner($shop['id']) + ['If-Match' => '1'];
        foreach ([['tax_rate' => 101], ['tax_rate' => 'abc'], ['delivery_fee' => 'a lot'], ['languages' => ['de']], ['currency' => 'EUR'], ['clear_logo' => 'yes'], ['bank' => ['holder' => 'Awa', 'account' => 'FR14 2004 1010 0505 0001 3M02 607']], ['siret' => '123']] as $body) {
            [$status, $error] = $this->call('PATCH', '/api/v1/shop', $body, $headers);
            self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']], json_encode($body));
        }
    }

    public function testOnlyTheOwnerEditsAndAVendorOnlyReads(): void
    {
        $shop = $this->open();
        $vendor = $this->as('vendor', $shop['id'], self::VENDOR);
        [$status] = $this->call('GET', '/api/v1/shop', null, $vendor);
        self::assertSame(200, $status);
        foreach ([['PATCH', '/api/v1/shop'], ['GET', '/api/v1/members'], ['POST', '/api/v1/invitations'], ['GET', '/api/v1/invitations']] as [$method, $uri]) {
            [$status, $error] = $this->call($method, $uri, $method === 'GET' ? null : ['email' => 'a@b.co'], $vendor + ['If-Match' => '1']);
            self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']], "{$method} {$uri}");
        }
        [$status] = $this->call('GET', '/api/v1/shop', null, $this->as('admin'));
        self::assertSame(403, $status, 'an administrator has no shop of their own');
    }

    public function testAnInvitationBringsAVendorInAndTheTeamIsManaged(): void
    {
        $shop = $this->open();
        $owner = $this->owner($shop['id']);
        [$status, $invitation] = $this->call('POST', '/api/v1/invitations', ['email' => 'Moussa@Example.com'], $owner);
        self::assertSame([201, 'vendor', 'pending', false], [$status, $invitation['role'], $invitation['status'], $invitation['emailed']]);
        self::assertMatchesRegularExpression('#^http://localhost:5173/invitations/[\w-]{43}$#', $invitation['accept_url']);
        $token = substr((string) $invitation['accept_url'], strlen('http://localhost:5173/invitations/'));
        [, $pending] = $this->call('GET', '/api/v1/invitations', null, $owner);
        self::assertSame([$invitation['id']], array_column($pending, 'id'));
        self::assertArrayNotHasKey('token', $pending[0]);

        // the wrong account, an unverified one, then the right one
        [$status] = $this->call('POST', "/api/v1/invitations/{$token}/accept", null, $this->user(self::STRANGER, 'other@example.com'));
        self::assertSame(403, $status);
        [$status] = $this->call('POST', "/api/v1/invitations/{$token}/accept", null, $this->user(self::VENDOR, 'moussa@example.com', false));
        self::assertSame(403, $status);
        [$status, $joined] = $this->call('POST', "/api/v1/invitations/{$token}/accept", null, $this->user(self::VENDOR, 'moussa@example.com'));
        self::assertSame([200, 'vendor', $shop['id']], [$status, $joined['role'], $joined['shop_id']]);
        [$status, $error] = $this->call('POST', "/api/v1/invitations/{$token}/accept", null, $this->user(self::VENDOR, 'moussa@example.com'));
        self::assertSame([404, 'NOT_FOUND'], [$status, $error['code']], 'a link is used once');
        [, $pending] = $this->call('GET', '/api/v1/invitations', null, $owner);
        self::assertSame([], $pending);

        [, $team] = $this->call('GET', '/api/v1/members', null, $owner);
        self::assertSame([['awa@example.com', 'owner'], ['moussa@example.com', 'vendor']], array_map(static fn (array $m): array => [$m['email'], $m['role']], $team));
        [, $me] = $this->call('GET', '/api/v1/me', null, $this->user(self::VENDOR, 'moussa@example.com'));
        self::assertSame('vendor', $me['shops'][0]['role']);

        // deactivate the vendor: they lose their shop; the owner cannot demote themselves
        [$status, $team] = $this->call('PATCH', '/api/v1/members/'.self::VENDOR, ['active' => false], $owner);
        self::assertSame([200, false], [$status, $team[1]['active']]);
        [, $me] = $this->call('GET', '/api/v1/me', null, $this->user(self::VENDOR, 'moussa@example.com'));
        self::assertSame([], $me['shops']);
        [$status, $error] = $this->call('PATCH', '/api/v1/members/'.self::OWNER, ['role' => 'vendor'], $owner);
        self::assertSame([422, 'SHOP_MUST_HAVE_AN_OWNER'], [$status, $error['code']]);
        [$status] = $this->call('PATCH', '/api/v1/members/'.self::STRANGER, ['active' => false], $owner);
        self::assertSame(404, $status);
        [$status] = $this->call('PATCH', '/api/v1/members/'.self::VENDOR, ['role' => 'admin'], $owner);
        self::assertSame(422, $status);
    }

    public function testInvitationsAreCountedAgainstThePlanRevokedAndNotRepeated(): void
    {
        $shop = $this->open();
        $owner = $this->owner($shop['id']);
        [$status, $first] = $this->call('POST', '/api/v1/invitations', ['email' => 'a@example.com'], $owner);
        self::assertSame(201, $status);
        [$status, $error] = $this->call('POST', '/api/v1/invitations', ['email' => 'b@example.com'], $owner);
        self::assertSame([402, 'PLAN_LIMIT_REACHED'], [$status, $error['code']], 'the demo allows 2 people: the owner and one pending');
        [$status] = $this->call('DELETE', '/api/v1/invitations/'.$first['id'], null, $owner);
        self::assertSame(204, $status);
        [$status, $error] = $this->call('DELETE', '/api/v1/invitations/'.$first['id'], null, $owner);
        self::assertSame([422, 'INVITATION_INVALID'], [$status, $error['code']]);
        [$status] = $this->call('DELETE', '/api/v1/invitations/0192e3a0-0000-7000-8000-0000000000ff', null, $owner);
        self::assertSame(404, $status);
        [$status, $error] = $this->call('POST', '/api/v1/invitations', ['email' => 'awa@example.com'], $owner);
        self::assertSame([409, 'ALREADY_EXISTS'], [$status, $error['code']]);
    }

    public function testAnotherShopsInvitationsAreInvisible(): void
    {
        $a = $this->open('Boutique A');
        [, $invitation] = $this->call('POST', '/api/v1/invitations', ['email' => 'a@example.com'], $this->owner($a['id']));
        [, $b] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique B', 'country' => 'SN'], $this->user(self::VENDOR, 'b@example.com'));
        [$status] = $this->call('DELETE', '/api/v1/invitations/'.$invitation['id'], null, $this->as('owner', $b['id'], self::VENDOR));
        self::assertSame(404, $status);
    }

    public function testTheGatewayAsksWhoMayActAndAnExpiredShopOnlyReachesItsBilling(): void
    {
        $shop = $this->open();
        $ask = static fn (string $user, string $shopId, array $more = []): array => ['X-Gnango-User-Id' => $user, 'X-Shop-Id' => $shopId] + $more;

        [$status, $decision] = $this->call('GET', '/api/v1/authz', null, $ask(self::OWNER, $shop['id']));
        self::assertSame([200, 'owner', 'starter', 'trial', false], [$status, $decision['role'], $decision['plan'], $decision['status'], $decision['blocked']]);
        self::assertContains('account.members.manage', $decision['permissions']);
        self::assertSame([$shop['id'], 'owner'], [$this->responseHeaders['x-gnango-shop-id'], $this->responseHeaders['x-gnango-role']]);

        [$status] = $this->call('GET', '/api/v1/authz', null, $ask(self::STRANGER, $shop['id']));
        self::assertSame(403, $status, 'not a member');
        [$status] = $this->call('GET', '/api/v1/authz', null, ['X-Gnango-User-Id' => self::OWNER, 'X-Shop-Id' => 'nope']);
        self::assertSame(422, $status);

        // an administrator suspends the shop: the gateway's forward-auth refuses everything but the billing
        $this->call('PUT', '/api/v1/shops/'.$shop['id'].'/subscription', ['plan' => 'standard', 'status' => 'suspended'], $this->as('admin'));
        [$status, $blocked] = $this->call('GET', '/api/v1/authz', null, $ask(self::OWNER, $shop['id']));
        self::assertSame([200, true, 'suspended'], [$status, $blocked['blocked'], $blocked['status']], 'without a forwarded URI the decision says it is blocked');
        self::assertSame([], $blocked['features']);
        [$status, $error] = $this->call('GET', '/api/v1/authz', null, $ask(self::OWNER, $shop['id'], ['X-Forwarded-Uri' => '/api/v1/products', 'X-Forwarded-Method' => 'GET']));
        self::assertSame([403, 'SHOP_SUSPENDED'], [$status, $error['code']]);
        foreach ([['GET', '/api/v1/shop'], ['GET', '/api/v1/shop/subscription'], ['POST', '/api/v1/shop/billing/payments'], ['GET', '/api/v1/me']] as [$method, $uri]) {
            [$status] = $this->call('GET', '/api/v1/authz', null, $ask(self::OWNER, $shop['id'], ['X-Forwarded-Uri' => $uri.'?x=1', 'X-Forwarded-Method' => $method]));
            self::assertSame(200, $status, "{$method} {$uri}");
        }
        [$status] = $this->call('GET', '/api/v1/authz', null, $ask(self::OWNER, $shop['id'], ['X-Forwarded-Uri' => '/api/v1/shop', 'X-Forwarded-Method' => 'PATCH']));
        self::assertSame(403, $status, 'reading the profile is allowed, editing it is not');
    }

    public function testTheMetaEndpointsNeedNoSignIn(): void
    {
        [$status, $countries] = $this->call('GET', '/api/v1/meta/countries');
        self::assertSame(200, $status);
        $byCode = array_column($countries, null, 'code');
        self::assertSame(['uemoa', 'XOF', '18.00', 'spi'], [$byCode['SN']['market'], $byCode['SN']['currency'], $byCode['SN']['tax_rate'], $byCode['SN']['payout_provider']]);
        self::assertSame(['EUR', 'USD'], $byCode['FR']['currencies']);
        self::assertStringContainsString('max-age=3600', $this->responseHeaders['cache-control']);
        [$status, $config] = $this->call('GET', '/api/v1/meta/client-config');
        self::assertSame([200, ['v1']], [$status, $config['api_versions']]);
    }
}
