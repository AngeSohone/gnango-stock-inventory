<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Domain\PortfolioLink;
use Gnango\Account\Infrastructure\Connect\FakeProvisioner;
use Gnango\Account\Infrastructure\Mail\RecordingMailer;
use Gnango\Account\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Tests\ApiTestCase;

final class PlatformShopsTest extends ApiTestCase
{
    private const ADMIN = '0192e3a0-0000-7000-8000-0000000000ad';
    private const OWNER = '0192e3a0-0000-7000-8000-0000000000a1';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @return array<string, string> */
    private function admin(?string $version = null): array
    {
        return $this->as('admin', null, self::ADMIN) + ($version === null ? [] : ['If-Match' => '"'.$version.'"']);
    }

    private function mailer(): RecordingMailer
    {
        $mailer = $this->kernel->getContainer()->get(RecordingMailer::class);
        \assert($mailer instanceof RecordingMailer);

        return $mailer;
    }

    private function provisioner(): FakeProvisioner
    {
        $provisioner = $this->kernel->getContainer()->get(FakeProvisioner::class);
        \assert($provisioner instanceof FakeProvisioner);

        return $provisioner;
    }

    /** @return array<string, mixed> */
    private function create(string $name = 'Boutique Awa', string $email = 'awa@example.com', string $country = 'SN'): array
    {
        [$status, $created] = $this->call('POST', '/api/v1/admin/shops', ['name' => $name, 'country' => $country, 'owner_email' => $email], $this->admin());
        self::assertSame(201, $status, json_encode($created));

        return $created;
    }

    public function testOpeningAShopForAnOwnerGrantsBusinessForTheTrialAndReturnsTheInvitationLink(): void
    {
        $created = $this->create();
        $shop = $created['shop'];
        self::assertSame(['Boutique Awa', 'boutique-awa', 'XOF', [], 'awa@example.com', 0], [$shop['name'], $shop['slug'], $shop['currency'], $shop['owners'], $shop['pending_owner'], $shop['members']]);
        self::assertSame(['business', 'active', null], [$shop['subscription']['plan'], $shop['subscription']['status'], $shop['subscription']['max_users']]);
        self::assertNotNull($shop['subscription']['period_end']);
        self::assertMatchesRegularExpression('#^http://localhost:5173/invitations/[A-Za-z0-9_-]{30,}$#', $created['invitation_url']);
        self::assertFalse($created['emailed']);

        $types = array_map(static fn ($e): string => $e->type(), $this->events()->published());
        self::assertContains('account.shop.created.v1', $types);
        self::assertContains('account.member.invited.v1', $types);
        $changed = array_values(array_filter($this->events()->published(), static fn ($e): bool => $e->type() === 'account.subscription.changed.v1'));
        self::assertSame('business', end($changed)->data()['plan'], 'the other services learn the plan');
    }

    public function testTheOwnerIsEmailedWithATemporaryPasswordWhenSmtpAndKeycloakAreConfigured(): void
    {
        $this->mailer()->enabled = true;
        $this->provisioner()->enabled = true;
        $created = $this->create();
        self::assertTrue($created['emailed']);
        self::assertSame(['awa@example.com'], $this->provisioner()->created);
        $mail = $this->mailer()->sent[0];
        self::assertSame(['invitation', 'awa@example.com', 'owner', 'Temp0rary1234Pwd', 7, $created['invitation_url']], [$mail['kind'], $mail['to'], $mail['role'], $mail['password'], $mail['days'], $mail['link']]);
    }

    public function testAnOwnerWhoAlreadyHasAnAccountGetsNoPasswordAndAProvisioningFailureNeverBlocksTheInvitation(): void
    {
        $this->mailer()->enabled = true;
        $this->provisioner()->enabled = true;
        $this->provisioner()->existing = ['known@example.com'];
        $this->create('Boutique A', 'known@example.com');
        self::assertNull($this->mailer()->sent[0]['password']);

        $this->provisioner()->fails = true;
        $created = $this->create('Boutique B', 'new@example.com');
        self::assertTrue($created['emailed']);
        self::assertNull($this->mailer()->sent[1]['password'], 'the owner is invited all the same');
        self::assertNotEmpty($created['invitation_url']);
    }

    public function testTheListSearchesNamesAndEmailsOfOwnersAndPendingInvitations(): void
    {
        $this->create('Boutique Awa', 'awa@example.com');
        $this->create('Atelier Fatou', 'fatou@example.com', 'FR');

        [$status, $all] = $this->call('GET', '/api/v1/admin/shops', null, $this->admin());
        self::assertSame([200, ['Boutique Awa', 'Atelier Fatou']], [$status, array_column($all, 'name')]);
        [, $byName] = $this->call('GET', '/api/v1/admin/shops?q=ATELIER', null, $this->admin());
        self::assertSame(['Atelier Fatou'], array_column($byName, 'name'));
        [, $byMail] = $this->call('GET', '/api/v1/admin/shops?q=awa@', null, $this->admin());
        self::assertSame(['Boutique Awa'], array_column($byMail, 'name'));
        [, $none] = $this->call('GET', '/api/v1/admin/shops?q=zzz', null, $this->admin());
        self::assertSame([], $none);
    }

    public function testOneShopRenameAndProductTypesKeepTheAddress(): void
    {
        $id = $this->create()['shop']['id'];
        [$status, $one] = $this->call('GET', '/api/v1/admin/shops/'.$id, null, $this->admin());
        self::assertSame([200, 'awa@example.com'], [$status, $one['pending_owner']]);
        self::assertSame('"'.$one['subscription']['version'].'"', $this->responseHeaders['etag']);

        [, $renamed] = $this->call('PATCH', '/api/v1/admin/shops/'.$id, ['name' => 'Chez Awa'], $this->admin());
        self::assertSame(['Chez Awa', 'boutique-awa'], [$renamed['name'], $renamed['slug']]);
        [, $typed] = $this->call('PUT', '/api/v1/admin/shops/'.$id.'/product-types', ['product_types' => ['clothing', 'beauty']], $this->admin());
        self::assertSame(['clothing', 'beauty'], $typed['product_types']);
        $updated = array_values(array_filter($this->events()->published(), static fn ($e): bool => $e->type() === 'account.shop.updated.v1'));
        self::assertSame(['Chez Awa', ['clothing', 'beauty']], [$updated[0]->data()['name'], end($updated)->data()['product_types']]);

        [$missing] = $this->call('GET', '/api/v1/admin/shops/0192e3a0-0000-7000-8000-00000000ffff', null, $this->admin());
        self::assertSame(404, $missing);
    }

    public function testChangingTheSubscriptionKeepsWhatIsNotGivenAndGuardsWithIfMatch(): void
    {
        $id = $this->create()['shop']['id'];
        [, $one] = $this->call('GET', '/api/v1/admin/shops/'.$id, null, $this->admin());
        $version = (string) $one['subscription']['version'];

        [$status, $changed] = $this->call('PATCH', '/api/v1/admin/shops/'.$id.'/subscription', ['plan' => 'standard', 'features' => ['analytics' => false], 'spi' => ['enabled' => true, 'account_id' => 'MERCH-SN-0042']], $this->admin($version));
        self::assertSame(200, $status, json_encode($changed));
        self::assertSame(['standard', 'MERCH-SN-0042', (int) $version + 1], [$changed['subscription']['plan'], $changed['subscription']['spi_merchant_id'], $changed['subscription']['version']]);
        self::assertSame(['analytics' => false], $changed['subscription']['overrides']);
        self::assertSame($one['subscription']['period_end'], $changed['subscription']['period_end'], 'the period stays');

        [$status, $conflict] = $this->call('PATCH', '/api/v1/admin/shops/'.$id.'/subscription', ['plan' => 'business'], $this->admin($version));
        self::assertSame([409, 'VERSION_CONFLICT'], [$status, $conflict['code']]);

        [, $off] = $this->call('PATCH', '/api/v1/admin/shops/'.$id.'/subscription', ['spi' => ['enabled' => false], 'features' => ['analytics' => null], 'period_end' => '2027-06-30T00:00:00+00:00'], $this->admin());
        self::assertSame([null, [], '2027-06-30T00:00:00+00:00'], [$off['subscription']['spi_merchant_id'], (array) $off['subscription']['overrides'], $off['subscription']['period_end']]);
    }

    public function testThePeriodAndThePlanMustAgree(): void
    {
        $id = $this->create()['shop']['id'];
        foreach ([
            [['trial_ends_at' => '2027-01-01T00:00:00+00:00'], 'trial_ends_at'],
            [['plan' => 'starter'], 'trial_ends_at'],
            [['spi' => ['enabled' => 'yes']], 'spi'],
            [['plan' => 'enterprise'], 'plan'],
        ] as [$body, $field]) {
            [$status, $error] = $this->call('PATCH', '/api/v1/admin/shops/'.$id.'/subscription', $body, $this->admin());
            self::assertSame(422, $status, json_encode($body));
            self::assertSame($field, $error['details']['field'] ?? null, json_encode($body));
        }
        // from the demo to a paid plan: say until when
        $demo = $this->create('Boutique Demo', 'demo@example.com');
        [, $starter] = $this->call('POST', '/api/v1/admin/shops', ['name' => 'Starter Shop', 'country' => 'SN', 'owner_email' => 's@example.com', 'plan' => 'starter', 'trial_days' => 10], $this->admin());
        self::assertSame(['starter', 'trial'], [$starter['shop']['subscription']['plan'], $starter['shop']['subscription']['status']]);
        [$status, $error] = $this->call('PATCH', '/api/v1/admin/shops/'.$starter['shop']['id'].'/subscription', ['plan' => 'standard'], $this->admin());
        self::assertSame([422, 'period_end'], [$status, $error['details']['field']]);
        self::assertNotEmpty($demo);
    }

    public function testRepublishingAnnouncesEveryShopAgain(): void
    {
        $this->create('Boutique A', 'a@example.com');
        $this->create('Boutique B', 'b@example.com');
        $before = count($this->events()->published());
        [$status, $out] = $this->call('POST', '/api/v1/admin/shops/republish', null, $this->admin());
        self::assertSame([200, 2], [$status, $out['republished']]);
        $new = array_slice($this->events()->published(), $before);
        self::assertSame(2, count(array_filter($new, static fn ($e): bool => $e->type() === 'account.shop.updated.v1')));
        self::assertSame(2, count(array_filter($new, static fn ($e): bool => $e->type() === 'account.subscription.changed.v1')));
    }

    public function testOnlyAdministratorsAdministerShops(): void
    {
        $id = $this->create()['shop']['id'];
        $owner = $this->as('owner', $id, self::OWNER);
        foreach ([['GET', '/api/v1/admin/shops'], ['GET', '/api/v1/admin/shops/'.$id], ['PATCH', '/api/v1/admin/shops/'.$id], ['PUT', '/api/v1/admin/shops/'.$id.'/product-types'], ['PATCH', '/api/v1/admin/shops/'.$id.'/subscription'], ['POST', '/api/v1/admin/shops/republish'], ['POST', '/api/v1/admin/portfolio-links']] as [$method, $uri]) {
            [$status, $error] = $this->call($method, $uri, $method === 'GET' ? null : ['name' => 'x'], $owner);
            self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']], $uri);
        }
    }

    public function testAPortfolioLinkOpensThePageForADayThenExpires(): void
    {
        [$status, $link] = $this->call('POST', '/api/v1/admin/portfolio-links', null, $this->admin());
        self::assertSame(201, $status);
        self::assertMatchesRegularExpression('#^http://localhost:5173/portfolio\?t=v1\.\d+\.[0-9a-f]{16}\.[A-Za-z0-9_-]+$#', $link['url']);
        $token = substr($link['url'], strpos($link['url'], '?t=') + 3);

        [$ok, $page] = $this->call('GET', '/api/v1/meta/portfolio?token='.$token);
        self::assertSame([200, 'noindex, nofollow'], [$ok, $this->responseHeaders['x-robots-tag']]);
        self::assertSame('Ange SOHONE', $page['data']['name']);

        [$bad, $problem] = $this->call('GET', '/api/v1/meta/portfolio?token='.$token.'x');
        self::assertSame([404, 'LINK_INVALID', 'noindex, nofollow'], [$bad, $problem['code'], $this->responseHeaders['x-robots-tag']]);
        self::assertStringStartsWith('application/problem+json', $this->responseHeaders['content-type']);
        [$none] = $this->call('GET', '/api/v1/meta/portfolio');
        self::assertSame(404, $none);
    }

    public function testThePortfolioLinkIsSignedAndExpires(): void
    {
        $now = new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
        [$token, $expires] = PortfolioLink::issue('secret', $now);
        self::assertSame('2026-12-06T10:00:00+00:00', $expires->format(\DATE_ATOM));
        self::assertSame(PortfolioLink::VALID, PortfolioLink::check('secret', $token, $now->modify('+23 hours')));
        self::assertSame(PortfolioLink::EXPIRED, PortfolioLink::check('secret', $token, $now->modify('+24 hours')));
        self::assertSame(PortfolioLink::INVALID, PortfolioLink::check('other-secret', $token, $now), 'another secret: not ours');
        $parts = explode('.', $token);
        $parts[1] = (string) ((int) $parts[1] + 86400);
        self::assertSame(PortfolioLink::INVALID, PortfolioLink::check('secret', implode('.', $parts), $now), 'a stretched expiry breaks the signature');
        self::assertSame(PortfolioLink::INVALID, PortfolioLink::check('', $token, $now));
        self::assertSame(PortfolioLink::INVALID, PortfolioLink::check('secret', 'v1.1.2', $now));
    }
}
