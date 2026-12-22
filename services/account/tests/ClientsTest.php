<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Application\Integrations;
use Gnango\Account\Domain\IntegrationEnvironment;
use Gnango\Account\Infrastructure\Connect\KeycloakProvisioner;
use Gnango\Account\Infrastructure\Connect\PayPalConnect;
use Gnango\Account\Infrastructure\Connect\StripeConnect;
use Gnango\Account\Infrastructure\InMemoryIntegrationRepository;
use Gnango\Account\Infrastructure\Mail\MailTemplates;
use Gnango\Account\Infrastructure\Mail\SmtpMailer;
use Gnango\Account\Infrastructure\SodiumSecretBox;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\UpstreamError;
use Gnango\Kernel\Event\InMemoryEventBus;
use Gnango\Kernel\Persistence\InMemoryUnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Role;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class ClientsTest extends TestCase
{
    private function integrations(): Integrations
    {
        return new Integrations(new InMemoryIntegrationRepository(), new SodiumSecretBox([base64_encode(random_bytes(32))]), new InMemoryEventBus(), new FixedClock(new \DateTimeImmutable('2026-01-01T00:00:00+00:00')), new InMemoryUnitOfWork());
    }

    public function testStripeUsesThePlatformKeyAnAdministratorSetAndRefusesWithoutOne(): void
    {
        $integrations = $this->integrations();
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = [$method, $url, $options['headers'] ?? [], $options['body'] ?? ''];

            return new MockResponse(str_contains($url, 'account_links') ? '{"url":"https://connect.stripe.com/setup/x"}' : '{"id":"acct_1Created00001","details_submitted":true,"charges_enabled":true}');
        });
        $stripe = new StripeConnect($http, $integrations, '', 'https://stripe.test');

        try {
            $stripe->isReady('acct_1Created00001');
            self::fail('no key configured');
        } catch (UpstreamError $e) {
            self::assertSame(['PAYMENT_UNAVAILABLE', 503], [$e->code(), $e->status()]);
        }
        self::assertSame([], $seen, 'nothing leaves without a key');

        $admin = new Actor('0192e3a0-0000-7000-8000-0000000000ad', null, Role::ADMIN);
        $integrations->configure($admin, 'stripe', null, IntegrationEnvironment::SANDBOX, true, ['publishable_key' => 'pk_test_51AbcdefGhij'], ['secret_key' => 'sk_test_51AbcdefGhijKLMN4242', 'webhook_secret' => 'whsec_abcdefghij1234']);
        self::assertSame('acct_1Created00001', $stripe->createAccount('shop-1', 'FR', 'a@b.fr', 'Boutique'));
        self::assertSame('https://connect.stripe.com/setup/x', $stripe->onboardingLink('acct_1Created00001', 'https://w/return', 'https://w/refresh'));
        self::assertTrue($stripe->isReady('acct_1Created00001'));
        self::assertSame('POST', $seen[0][0]);
        self::assertSame('https://stripe.test/v1/accounts', $seen[0][1]);
        $headers = implode("\n", $seen[0][2]);
        self::assertStringContainsString('Authorization: Bearer sk_test_51AbcdefGhijKLMN4242', $headers);
        self::assertStringContainsString('Idempotency-Key: gnango-account-shop-1', $headers);
        self::assertStringContainsString('metadata%5Bshop_id%5D=shop-1', (string) $seen[0][3]);
    }

    public function testStripeFallsBackToTheEnvironmentKeyAndReportsRefusals(): void
    {
        $refused = new StripeConnect(new MockHttpClient(new MockResponse('{"error":{"message":"nope"}}', ['http_code' => 400])), $this->integrations(), 'sk_test_env', 'https://stripe.test');
        $this->expectException(UpstreamError::class);
        $refused->isReady('acct_1Created00001');
    }

    public function testStripeNotReadyUntilDetailsAreSubmittedAndChargesEnabled(): void
    {
        $stripe = new StripeConnect(new MockHttpClient(new MockResponse('{"details_submitted":true,"charges_enabled":false}')), $this->integrations(), 'sk_test_env');
        self::assertFalse($stripe->isReady('acct_1Created00001'));
    }

    public function testPaypalOnboardingAndStatus(): void
    {
        $calls = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = $method.' '.$url;
            if (str_ends_with($url, '/v1/oauth2/token')) {
                return new MockResponse('{"access_token":"tok"}');
            }
            if (str_contains($url, 'partner-referrals')) {
                self::assertStringContainsString('"tracking_id":"shop-1"', (string) $options['body']);

                return new MockResponse('{"links":[{"rel":"self","href":"https://x"},{"rel":"action_url","href":"https://paypal.test/signup"}]}');
            }

            return new MockResponse('{"merchant_id":"ABCD1234EFGH","payments_receivable":true,"primary_email_confirmed":true}');
        });
        $paypal = new PayPalConnect($http, 'id', 'secret', 'PARTNER1', 'https://pp.test');
        self::assertSame('https://paypal.test/signup', $paypal->signupLink('shop-1', 'https://w/return'));
        self::assertSame(['ABCD1234EFGH', true], $paypal->status('shop-1'));
        self::assertContains('GET https://pp.test/v1/customer/partners/PARTNER1/merchant-integrations?tracking_id=shop-1', $calls);
    }

    public function testPaypalWithoutPlatformCredentialsIsUnavailable(): void
    {
        $this->expectException(UpstreamError::class);
        (new PayPalConnect(new MockHttpClient(), '', '', ''))->signupLink('shop-1', 'https://w/return');
    }

    public function testPaypalMerchantNotYetCreatedAndRefusedCredentials(): void
    {
        $none = new PayPalConnect(new MockHttpClient([new MockResponse('{"access_token":"tok"}'), new MockResponse('{}')]), 'id', 'secret', 'P1');
        self::assertSame([null, false], $none->status('shop-1'));
        $this->expectException(UpstreamError::class);
        (new PayPalConnect(new MockHttpClient(new MockResponse('{}', ['http_code' => 401])), 'id', 'secret', 'P1'))->status('shop-1');
    }

    public function testKeycloakCreatesAnAccountWithATemporaryPasswordOnlyWhenNoneExists(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['body'] ?? ''];
            if (str_contains($url, '/openid-connect/token')) {
                return new MockResponse('{"access_token":"admin-token"}');
            }
            if ($method === 'GET') {
                return new MockResponse(str_contains($url, 'known%40example.com') ? '[{"id":"u1"}]' : '[]');
            }

            return new MockResponse('', ['http_code' => 201]);
        });
        $keycloak = new KeycloakProvisioner($http, 'http://kc', 'gnango', 'gnango-account', 'secret');

        $password = $keycloak->provision('  New@Example.com ');
        self::assertNotNull($password);
        self::assertMatchesRegularExpression('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)[A-Za-z0-9]{16}$/', $password);
        $create = end($requests);
        self::assertSame(['POST', 'http://kc/admin/realms/gnango/users'], [$create[0], $create[1]]);
        $user = json_decode((string) $create[2], true);
        self::assertSame(['new@example.com', true, ['UPDATE_PASSWORD']], [$user['email'], $user['emailVerified'], $user['requiredActions']]);
        self::assertSame([['type' => 'password', 'value' => $password, 'temporary' => true]], $user['credentials']);

        self::assertNull($keycloak->provision('known@example.com'), 'an existing account is left alone');
        self::assertTrue($keycloak->enabled());
    }

    public function testKeycloakTreatsAConflictAsAnExistingAccountAndRefusalsAsErrors(): void
    {
        $conflict = new MockHttpClient([new MockResponse('{"access_token":"t"}'), new MockResponse('[]'), new MockResponse('', ['http_code' => 409])]);
        self::assertSame(16, strlen((string) (new KeycloakProvisioner($conflict, 'http://kc', 'gnango', 'c', 's'))->provision('a@b.fr')));

        $this->expectException(UpstreamError::class);
        (new KeycloakProvisioner(new MockHttpClient(new MockResponse('{}', ['http_code' => 401])), 'http://kc', 'gnango', 'c', 's'))->provision('a@b.fr');
    }

    public function testTemplatesRenderBothLanguagesAndEscapeTheShopName(): void
    {
        [$subject, $text, $html] = MailTemplates::invitation('Chez <b>Awa</b>', 'vendor', 'http://w/invitations/abc', 'fr', 7, 'moussa@example.com', 'Temp0rary1234Pwd');
        self::assertSame('Vous êtes invité(e) à rejoindre Chez <b>Awa</b> sur Gnango', $subject);
        self::assertStringContainsString('en tant que vendeur', $text);
        self::assertStringContainsString("moussa@example.com et ce mot de passe temporaire :\nTemp0rary1234Pwd", $text);
        self::assertStringContainsString('Chez &lt;b&gt;Awa&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>Awa</b>', $html);

        [$subject, $text] = MailTemplates::invitation('Awa', 'owner', 'http://w/i/x', 'en', 7);
        self::assertSame(['You are invited to join Awa on Gnango', true], [$subject, str_contains($text, 'as owner')]);
        self::assertStringNotContainsString('temporary password', $text);

        [$subject, $text, $html] = MailTemplates::payoutConfirmation('Awa', 'spi', '…0001', 'http://w/payout/confirm/x.y', 'en');
        self::assertSame('Confirm the payout account of Awa', $subject);
        self::assertStringContainsString('(SPI, …0001)', $text);
        self::assertStringContainsString("href='http://w/payout/confirm/x.y'", $html);
        [, $french] = MailTemplates::payoutConfirmation('Awa', 'stripe', '…4242', 'http://w/p', 'de');
        self::assertStringContainsString('Confirmer ce compte', $french, 'an unknown language falls back to French');
    }

    public function testTheSmtpMailerBuildsTheMessageAndNeverThrowsOnAFailure(): void
    {
        $sent = [];
        $transport = new class($sent) implements MailerInterface {
            /** @param list<Email> $sent */
            public function __construct(public array &$sent)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                \assert($message instanceof Email);
                $this->sent[] = $message;
            }
        };
        $mailer = new SmtpMailer($transport, 'Gnango <no-reply@gnango.app>');
        self::assertTrue($mailer->enabled());
        $mailer->sendInvitation('moussa@example.com', 'Awa', 'vendor', 'http://w/i/x', 'fr', 7);
        $mailer->sendPayoutConfirmation('awa@example.com', 'Awa', 'stripe', '…4242', 'http://w/p', 'en');
        self::assertCount(2, $sent);
        self::assertSame(['no-reply@gnango.app', 'moussa@example.com'], [$sent[0]->getFrom()[0]->getAddress(), $sent[0]->getTo()[0]->getAddress()]);
        self::assertSame('auto-generated', $sent[0]->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
        self::assertNotNull($sent[0]->getHtmlBody());

        $failing = new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new TransportException('connection refused');
            }
        };
        (new SmtpMailer($failing, 'no-reply@gnango.app'))->sendInvitation('a@b.fr', 'Awa', 'vendor', 'http://w', 'fr', 7);
        $this->addToAssertionCount(1);
    }
}
