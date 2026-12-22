<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Domain\Providers;
use Gnango\Account\Infrastructure\SecretBoxFactory;
use Gnango\Account\Infrastructure\SodiumSecretBox;
use Gnango\Account\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Tests\ApiTestCase;

final class IntegrationsTest extends ApiTestCase
{
    private const ADMIN = '0192e3a0-0000-7000-8000-0000000000ad';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @return array<string, string> */
    private function admin(?string $version = null): array
    {
        return $this->as('admin', null, self::ADMIN) + ($version === null ? [] : ['If-Match' => '"'.$version.'"']);
    }

    private const STRIPE = ['publishable_key' => 'pk_test_51AbcdefGhij'];
    private const STRIPE_SECRETS = ['secret_key' => 'sk_test_51AbcdefGhijKLMN4242', 'webhook_secret' => 'whsec_abcdefghij1234'];

    public function testEveryProviderIsListedAndUnconfiguredOnesStartAtVersionZero(): void
    {
        [$status, $list] = $this->call('GET', '/api/v1/admin/integrations', null, $this->admin());
        self::assertSame(200, $status);
        self::assertSame(['stripe', 'spi', 'meta', 'whatsapp', 'tiktok_shop'], array_column($list, 'provider'));
        self::assertSame([0, false, false], [$list[0]['version'], $list[0]['enabled'], $list[0]['configured']]);
        self::assertSame(['publishable_key', 'secret_key', 'webhook_secret'], $list[0]['missing']);
    }

    public function testSecretsAreWriteOnlyAndOnlyAMaskedHintComesBack(): void
    {
        [$status, $one] = $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['settings' => self::STRIPE, 'secrets' => self::STRIPE_SECRETS, 'enabled' => true], $this->admin());
        self::assertSame([200, true, true, 1], [$status, $one['enabled'], $one['configured'], $one['version']]);
        self::assertSame('"1"', $this->responseHeaders['etag']);
        $fields = array_column($one['fields'], null, 'name');
        self::assertSame(['sk_test_…4242', true, null], [$fields['secret_key']['hint'], $fields['secret_key']['is_set'], $fields['secret_key']['value']]);
        self::assertSame('pk_test_51AbcdefGhij', $fields['publishable_key']['value']);
        self::assertStringNotContainsString('51AbcdefGhijKLMN', json_encode($one, JSON_THROW_ON_ERROR));

        [$status, $conflict] = $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['enabled' => false], $this->admin('7'));
        self::assertSame([409, 'VERSION_CONFLICT'], [$status, $conflict['code']]);
        [, $off] = $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['enabled' => false], $this->admin('1'));
        self::assertSame([false, 2], [$off['enabled'], $off['version']]);
    }

    public function testTheAuditEventNamesTheChangedFieldsNeverTheirValues(): void
    {
        $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['settings' => self::STRIPE, 'secrets' => self::STRIPE_SECRETS], $this->admin());
        $events = array_values(array_filter($this->events()->published(), static fn ($e): bool => $e->type() === 'account.platform_integration.configured.v1'));
        self::assertCount(1, $events);
        self::assertNull($events[0]->shopId());
        self::assertSame(['publishable_key', 'secret_key', 'webhook_secret'], $events[0]->data()['changed_fields']);
        self::assertStringNotContainsString('sk_test', json_encode($events[0]->data(), JSON_THROW_ON_ERROR));
        $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['settings' => self::STRIPE], $this->admin('1'));
        self::assertCount(1, array_filter($this->events()->published(), static fn ($e): bool => $e->type() === 'account.platform_integration.configured.v1'), 'nothing changed: nothing announced');
    }

    public function testFormatsAndTheEnvironmentAreChecked(): void
    {
        [$status, $error] = $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['secrets' => ['secret_key' => 'not-a-key']], $this->admin());
        self::assertSame([422, 'INVALID_INTEGRATION_SETTING', 'secret_key'], [$status, $error['code'], $error['details']['field']]);

        [$status, $error] = $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['secrets' => ['secret_key' => 'sk_live_51AbcdefGhijKLMN4242']], $this->admin());
        self::assertSame([422, 'secret_key'], [$status, $error['details']['field']], 'a live key in sandbox');

        [$status] = $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['settings' => self::STRIPE, 'secrets' => self::STRIPE_SECRETS], $this->admin());
        self::assertSame(200, $status);
        [$status, $error] = $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['environment' => 'production'], $this->admin('1'));
        self::assertSame([422, 'INVALID_INTEGRATION_SETTING'], [$status, $error['code']], 'the stored test keys do not fit production');

        [$status, $error] = $this->call('PATCH', '/api/v1/admin/integrations/spi', ['settings' => ['countries' => 'SN,FR']], $this->admin());
        self::assertSame([422, 'countries'], [$status, $error['details']['field']]);
    }

    public function testAnIncompleteIntegrationCannotBeEnabled(): void
    {
        [$status, $error] = $this->call('PATCH', '/api/v1/admin/integrations/meta', ['settings' => ['app_id' => '123456789'], 'enabled' => true], $this->admin());
        self::assertSame([422, 'INTEGRATION_INCOMPLETE'], [$status, $error['code']]);
        [, $list] = $this->call('GET', '/api/v1/admin/integrations/meta', null, $this->admin());
        self::assertSame([0, false], [$list['version'], $list['enabled']], 'nothing was saved');
    }

    public function testOptionalFieldsCanBeClearedRequiredOnesCannot(): void
    {
        $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['settings' => self::STRIPE + ['connect_client_id' => 'ca_abcdefghij12']], $this->admin());
        [, $cleared] = $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['settings' => ['connect_client_id' => null]], $this->admin('1'));
        self::assertNull(array_column($cleared['fields'], null, 'name')['connect_client_id']['value']);
        [$status, $error] = $this->call('PATCH', '/api/v1/admin/integrations/stripe', ['settings' => ['publishable_key' => null]], $this->admin('2'));
        self::assertSame([422, 'INVALID_INTEGRATION_SETTING'], [$status, $error['code']]);
    }

    public function testOnlyAdministratorsAndKnownProviders(): void
    {
        foreach (['owner', 'vendor'] as $role) {
            [$status, $error] = $this->call('GET', '/api/v1/admin/integrations', null, $this->as($role, '0192e3a0-0000-7000-8000-0000000000b1'));
            self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']], $role);
        }
        [$status] = $this->call('GET', '/api/v1/admin/integrations/paypal', null, $this->admin());
        self::assertSame(404, $status);
    }

    public function testTheSecretBoxSealsOpensAndRotatesKeys(): void
    {
        $old = base64_encode(random_bytes(32));
        $new = base64_encode(random_bytes(32));
        $sealed = (new SodiumSecretBox([$old]))->seal('sk_test_secret');
        self::assertStringNotContainsString('sk_test', $sealed);
        self::assertNotSame($sealed, (new SodiumSecretBox([$old]))->seal('sk_test_secret'), 'a fresh nonce each time');
        self::assertSame('sk_test_secret', (new SodiumSecretBox([$new, $old]))->open($sealed), 'the old key still opens it after rotation');
        $this->expectException(\RuntimeException::class);
        (new SodiumSecretBox([$new]))->open($sealed);
    }

    public function testTheDevelopmentKeyIsRefusedInProduction(): void
    {
        self::assertInstanceOf(SodiumSecretBox::class, SecretBoxFactory::create('', 'dev'));
        foreach (['', SodiumSecretBox::DEV_KEY] as $keys) {
            try {
                SecretBoxFactory::create($keys, 'prod');
                self::fail('production must refuse '.($keys === '' ? 'no key' : 'the development key'));
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMasking(): void
    {
        self::assertSame('sk_test_…4242', Providers::mask('sk_test_51AbcdefGhij4242'));
        self::assertSame('whsec_…', Providers::mask('whsec_short'), 'a short value shows no tail');
        self::assertSame('…', Providers::mask('0123456789'));
    }
}
