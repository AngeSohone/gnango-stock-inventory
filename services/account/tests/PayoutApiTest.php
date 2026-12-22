<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Infrastructure\Connect\FakeConnect;
use Gnango\Account\Infrastructure\Mail\RecordingMailer;
use Gnango\Account\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Tests\ApiTestCase;

final class PayoutApiTest extends ApiTestCase
{
    private const OWNER = '0192e3a0-0000-7000-8000-0000000000a1';
    private const VENDOR = '0192e3a0-0000-7000-8000-0000000000a2';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @return array<string, mixed> */
    private function open(string $country = 'SN'): array
    {
        [, $shop] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'country' => $country], ['X-Gnango-User-Id' => self::OWNER, 'X-Gnango-User-Email' => 'awa@example.com', 'X-Gnango-Email-Verified' => 'true']);

        return $shop;
    }

    /** @return array<string, string> */
    private function owner(string $shop, string $version = '1'): array
    {
        return $this->as('owner', $shop, self::OWNER) + ['If-Match' => '"'.$version.'"'];
    }

    private function mailer(): RecordingMailer
    {
        $mailer = $this->kernel->getContainer()->get(RecordingMailer::class);
        \assert($mailer instanceof RecordingMailer);

        return $mailer;
    }

    private function connect(): FakeConnect
    {
        $connect = $this->kernel->getContainer()->get(FakeConnect::class);
        \assert($connect instanceof FakeConnect);

        return $connect;
    }

    private function subscriptionVersion(string $shop): string
    {
        [, $sub] = $this->call('GET', '/api/v1/shop/subscription', null, $this->as('owner', $shop, self::OWNER));
        self::assertSame('"'.$sub['version'].'"', $this->responseHeaders['etag']);

        return (string) $sub['version'];
    }

    public function testWithoutMailTheAccountIsActiveAtOnceAndAnnounced(): void
    {
        $shop = $this->open();
        $version = $this->subscriptionVersion($shop['id']);
        [$status, $sub] = $this->call('PUT', '/api/v1/shop/payout-account', ['account_id' => 'SPI-AWA-0001'], $this->owner($shop['id'], $version));
        self::assertSame([200, 'SPI-AWA-0001', null], [$status, $sub['spi_merchant_id'], $sub['payout_pending']]);
        self::assertSame('"'.$sub['version'].'"', $this->responseHeaders['etag']);
        self::assertSame((int) $version + 1, $sub['version']);
        $types = array_map(static fn ($e): string => $e->type(), $this->events()->published());
        self::assertContains('account.payout_account.submitted.v1', $types);
        $changed = array_values(array_filter($this->events()->published(), static fn ($e): bool => $e->type() === 'account.subscription.changed.v1'));
        self::assertSame('SPI-AWA-0001', end($changed)->data()['spi_merchant_id']);
        $submitted = array_values(array_filter($this->events()->published(), static fn ($e): bool => $e->type() === 'account.payout_account.submitted.v1'));
        self::assertSame(['spi', '…0001'], [$submitted[0]->data()['provider'], $submitted[0]->data()['account_hint']]);
        self::assertStringNotContainsString('SPI-AWA', json_encode($submitted[0]->data(), JSON_THROW_ON_ERROR), 'the announcement carries only a masked hint');
    }

    public function testWithMailTheAccountWaitsForTheOwnerAndTheLinkActivatesItOnce(): void
    {
        $shop = $this->open('FR');
        $this->mailer()->enabled = true;
        // an old account is active; the new one replaces it only once confirmed
        $this->call('PUT', '/api/v1/shop/payout-account', ['account_id' => 'acct_1OldAccount01'], $this->owner($shop['id'], $this->subscriptionVersion($shop['id'])));
        $this->mailer()->sent = [];
        [$status, $sub] = $this->call('PUT', '/api/v1/shop/payout-account', ['account_id' => 'acct_1NewAccount02'], $this->owner($shop['id'], $this->subscriptionVersion($shop['id'])));
        self::assertSame([200, null, 'stripe'], [$status, $sub['stripe_account_id'], $sub['payout_pending']['provider']], 'sales stops offering card payments until it is confirmed');
        self::assertSame('…nt02', $sub['payout_pending']['account_hint']);
        self::assertCount(1, $this->mailer()->sent);
        $mail = $this->mailer()->sent[0];
        self::assertSame(['payout', 'awa@example.com', 'stripe'], [$mail['kind'], $mail['to'], $mail['provider']]);
        self::assertMatchesRegularExpression('#^http://localhost:5173/payout/confirm/'.$shop['id'].'\.[A-Za-z0-9_-]{20,}$#', $mail['link']);
        $token = substr($mail['link'], strlen('http://localhost:5173/payout/confirm/'));

        [$bad, $error] = $this->call('POST', '/api/v1/meta/payout-confirmations/'.$shop['id'].'.wrong-secret');
        self::assertSame([422, 'INVALID_VALUE'], [$bad, $error['code']]);
        [$ok, $active] = $this->call('POST', '/api/v1/meta/payout-confirmations/'.$token);
        self::assertSame([200, 'acct_1NewAccount02', null], [$ok, $active['stripe_account_id'], $active['payout_pending']]);
        [$again] = $this->call('POST', '/api/v1/meta/payout-confirmations/'.$token);
        self::assertSame(422, $again, 'a link works once');
    }

    public function testTheLinkIsUnknownOrMalformed(): void
    {
        [$status, $error] = $this->call('POST', '/api/v1/meta/payout-confirmations/nonsense');
        self::assertSame([404, 'NOT_FOUND'], [$status, $error['code']]);
        [$status] = $this->call('POST', '/api/v1/meta/payout-confirmations/0192e3a0-0000-7000-8000-00000000ffff.secret');
        self::assertSame(404, $status);
    }

    public function testTheAccountMatchesTheMarketAndIfMatchIsRequired(): void
    {
        $shop = $this->open();
        $version = $this->subscriptionVersion($shop['id']);
        [$status, $error] = $this->call('PUT', '/api/v1/shop/payout-account', ['account_id' => 'acct_1Stripe000001'], $this->owner($shop['id'], $version));
        self::assertSame(200, $status, 'any string of 3 to 120 characters is a valid SPI id');

        $fr = $this->open('FR');
        [$status, $error] = $this->call('PUT', '/api/v1/shop/payout-account', ['account_id' => 'not-a-stripe-id'], $this->owner($fr['id'], $this->subscriptionVersion($fr['id'])));
        self::assertSame([422, 'account_id'], [$status, $error['details']['field'] ?? null]);

        [$status, $error] = $this->call('PUT', '/api/v1/shop/payout-account', ['account_id' => 'acct_1Stripe000001'], $this->as('owner', $fr['id'], self::OWNER));
        self::assertSame([428, 'PRECONDITION_REQUIRED'], [$status, $error['code']]);
        [$status, $error] = $this->call('PUT', '/api/v1/shop/payout-account', ['account_id' => 'acct_1Stripe000001'], $this->owner($fr['id'], '99'));
        self::assertSame([409, 'VERSION_CONFLICT'], [$status, $error['code']]);
    }

    public function testOnlyTheOwnerHandlesPayouts(): void
    {
        $shop = $this->open();
        $vendor = $this->as('vendor', $shop['id'], self::VENDOR) + ['If-Match' => '"1"'];
        foreach ([['PUT', '/api/v1/shop/payout-account', ['account_id' => 'SPI-0001']], ['POST', '/api/v1/shop/paypal/connect', null], ['DELETE', '/api/v1/shop/paypal/connect', null], ['POST', '/api/v1/shop/stripe/onboarding', null], ['POST', '/api/v1/shop/stripe/onboarding/check', null]] as [$method, $uri, $body]) {
            [$status, $error] = $this->call($method, $uri, $body, $vendor);
            self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']], $uri);
        }
    }

    public function testStripeOnboardingCreatesTheAccountOnceAndActivatesItWhenReady(): void
    {
        $shop = $this->open('FR');
        $owner = $this->as('owner', $shop['id'], self::OWNER);
        [$status, $first] = $this->call('POST', '/api/v1/shop/stripe/onboarding', null, $owner);
        self::assertSame(200, $status);
        self::assertStringStartsWith('https://connect.stripe.test/setup/acct_1Fake', $first['url']);
        $this->call('POST', '/api/v1/shop/stripe/onboarding', null, $owner);
        self::assertCount(1, array_filter($this->connect()->calls, static fn (string $c): bool => str_starts_with($c, 'stripe.create')), 'the account is created once');
        self::assertContains('stripe.create:FR:awa@example.com', $this->connect()->calls);

        [, $pending] = $this->call('POST', '/api/v1/shop/stripe/onboarding/check', null, $owner);
        self::assertFalse($pending['ready']);
        self::assertNull($pending['subscription']['stripe_account_id'], 'card payments stay off until Stripe says the account is ready');
        self::assertNotNull($pending['subscription']['stripe_onboarding_id']);

        $this->connect()->stripeReady = true;
        [, $ready] = $this->call('POST', '/api/v1/shop/stripe/onboarding/check', null, $owner);
        self::assertTrue($ready['ready']);
        self::assertSame($ready['subscription']['stripe_onboarding_id'], $ready['subscription']['stripe_account_id']);
        $version = $ready['subscription']['version'];
        [, $again] = $this->call('POST', '/api/v1/shop/stripe/onboarding/check', null, $owner);
        self::assertSame($version, $again['subscription']['version'], 'checking again changes nothing');
    }

    public function testAShopPaidThroughSpiCannotStartStripe(): void
    {
        $shop = $this->open('SN');
        [$status, $error] = $this->call('POST', '/api/v1/shop/stripe/onboarding', null, $this->as('owner', $shop['id'], self::OWNER));
        self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']]);
    }

    public function testPaypalConnectionIsFoundFromTheTrackingIdAndCanBeCut(): void
    {
        $shop = $this->open('FR');
        $owner = $this->as('owner', $shop['id'], self::OWNER);
        [$status, $link] = $this->call('POST', '/api/v1/shop/paypal/connect', null, $owner);
        self::assertSame(200, $status);
        self::assertStringContainsString(rawurlencode('http://localhost:5173/connect/paypal/return'), $link['url']);

        [, $notYet] = $this->call('POST', '/api/v1/shop/paypal/connect/check', null, $owner);
        self::assertSame(['ready' => false, 'connected' => false], $notYet);
        $this->connect()->paypalMerchant = 'abcd1234efgh';
        [, $unconfirmed] = $this->call('POST', '/api/v1/shop/paypal/connect/check', null, $owner);
        self::assertSame(['ready' => false, 'connected' => false], $unconfirmed, 'a merchant that cannot receive payments yet is not connected');

        $this->connect()->paypalReady = true;
        [, $done] = $this->call('POST', '/api/v1/shop/paypal/connect/check', null, $owner);
        self::assertSame(['ready' => true, 'connected' => true], $done);
        [, $sub] = $this->call('GET', '/api/v1/shop/subscription', null, $owner);
        self::assertSame('ABCD1234EFGH', $sub['paypal_merchant_id']);
        [, $profile] = $this->call('GET', '/api/v1/shop', null, $owner);
        self::assertTrue($profile['paypal_connected']);

        [$status] = $this->call('DELETE', '/api/v1/shop/paypal/connect', null, $owner);
        self::assertSame(204, $status);
        [, $cut] = $this->call('GET', '/api/v1/shop/subscription', null, $owner);
        self::assertNull($cut['paypal_merchant_id']);
    }

    public function testWithoutAMailerTheInvitationOnlyReturnsItsLink(): void
    {
        $shop = $this->open();
        [, $quiet] = $this->call('POST', '/api/v1/invitations', ['email' => 'moussa@example.com', 'role' => 'vendor'], $this->as('owner', $shop['id'], self::OWNER));
        self::assertFalse($quiet['emailed']);
        self::assertSame([], $this->mailer()->sent);
    }

    public function testInvitationsAreEmailedWhenAMailerIsConfigured(): void
    {
        $shop = $this->open();
        $owner = $this->as('owner', $shop['id'], self::OWNER);
        $this->mailer()->enabled = true;
        [, $sent] = $this->call('POST', '/api/v1/invitations', ['email' => 'fatou@example.com', 'role' => 'vendor'], $owner);
        self::assertTrue($sent['emailed']);
        self::assertSame(['invitation', 'fatou@example.com', 'Boutique Awa', 'vendor', 7], [$this->mailer()->sent[0]['kind'], $this->mailer()->sent[0]['to'], $this->mailer()->sent[0]['shop'], $this->mailer()->sent[0]['role'], $this->mailer()->sent[0]['days']]);
        self::assertStringStartsWith('http://localhost:5173/invitations/', $this->mailer()->sent[0]['link']);
    }
}
