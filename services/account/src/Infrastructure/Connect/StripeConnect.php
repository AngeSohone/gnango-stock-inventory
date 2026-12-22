<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Connect;

use Gnango\Account\Application\Integrations;
use Gnango\Account\Application\StripeOnboarding;
use Gnango\Account\Domain\Provider;
use Gnango\Kernel\Error\UpstreamError;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Stripe Connect onboarding: Gnango creates the shop's own Express account, the owner finishes it on Stripe's page (identity,
 * IBAN: Stripe checks them as the law requires), and card payments then settle on that account. The platform key is the one an
 * administrator set in the Stripe integration (STRIPE_SECRET_KEY is the fallback for a deployment that configures it by environment).
 */
final readonly class StripeConnect implements StripeOnboarding
{
    public function __construct(private HttpClientInterface $http, private Integrations $integrations, private string $fallbackKey = '', private string $apiUrl = 'https://api.stripe.com', private ?LoggerInterface $logger = null)
    {
    }

    public function createAccount(string $shopId, string $country, ?string $email, string $name): string
    {
        $form = [
            'type' => 'express',
            'country' => $country,
            'capabilities[card_payments][requested]' => 'true',
            'capabilities[transfers][requested]' => 'true',
            'business_profile[name]' => mb_substr($name, 0, 120),
            'metadata[shop_id]' => $shopId,
        ];
        if ($email !== null && $email !== '') {
            $form['email'] = $email;
        }
        $body = $this->call('POST', '/v1/accounts', $form, "gnango-account-{$shopId}");

        return $this->text($body, 'id');
    }

    public function onboardingLink(string $accountId, string $returnUrl, string $refreshUrl): string
    {
        $body = $this->call('POST', '/v1/account_links', ['account' => $accountId, 'type' => 'account_onboarding', 'return_url' => $returnUrl, 'refresh_url' => $refreshUrl]);

        return $this->text($body, 'url');
    }

    public function isReady(string $accountId): bool
    {
        $body = $this->call('GET', '/v1/accounts/'.rawurlencode($accountId), null);

        return ($body['details_submitted'] ?? false) === true && ($body['charges_enabled'] ?? false) === true;
    }

    /**
     * @param ?array<string, string> $form
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $form, ?string $idempotencyKey = null): array
    {
        $secret = ($this->integrations->credentials(Provider::STRIPE)['secret_key'] ?? '') ?: $this->fallbackKey;
        if ($secret === '') {
            throw new UpstreamError('card payments are not set up on the platform yet: contact Gnango', 'PAYMENT_UNAVAILABLE', 503);
        }
        $headers = ['Authorization' => 'Bearer '.$secret];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return Upstream::call($this->http, 'Stripe', $method, rtrim($this->apiUrl, '/').$path, ['headers' => $headers] + ($form === null ? [] : ['body' => $form]), $this->logger);
    }

    /** @param array<string, mixed> $body */
    private function text(array $body, string $key): string
    {
        $value = $body[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new UpstreamError('Stripe gave an unexpected answer', 'PAYMENT_PROVIDER_ERROR');
        }

        return $value;
    }
}
