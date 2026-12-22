<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Connect;

use Gnango\Account\Application\PayPalOnboarding;
use Gnango\Kernel\Error\UpstreamError;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * PayPal for Partners: the owner connects their own business account in a few clicks, no copy-paste, and customers' payments go
 * straight to it, confirmed by PayPal itself. Gnango (the partner) holds the platform credentials; the shop is identified by its
 * merchant id, found again from the `tracking_id` we gave PayPal (the shop id), never from what the browser says.
 */
final readonly class PayPalConnect implements PayPalOnboarding
{
    public function __construct(private HttpClientInterface $http, private string $clientId = '', private string $clientSecret = '', private string $partnerId = '', private string $apiUrl = 'https://api-m.paypal.com', private ?LoggerInterface $logger = null)
    {
    }

    public function signupLink(string $shopId, string $returnUrl): string
    {
        $body = $this->call('POST', '/v2/customer/partner-referrals', [
            'tracking_id' => $shopId,
            'partner_config_override' => ['return_url' => $returnUrl, 'return_url_description' => 'Gnango'],
            'operations' => [[
                'operation' => 'API_INTEGRATION',
                'api_integration_preference' => ['rest_api_integration' => [
                    'integration_method' => 'PAYPAL',
                    'integration_type' => 'THIRD_PARTY',
                    'third_party_details' => ['features' => ['PAYMENT', 'REFUND']],
                ]],
            ]],
            'products' => ['EXPRESS_CHECKOUT'],
            'legal_consents' => [['type' => 'SHARE_DATA_CONSENT', 'granted' => true]],
        ]);
        foreach (is_array($body['links'] ?? null) ? $body['links'] : [] as $link) {
            if (is_array($link) && ($link['rel'] ?? null) === 'action_url' && is_string($link['href'] ?? null)) {
                return $link['href'];
            }
        }

        throw new UpstreamError('PayPal gave no sign-up page', 'PAYMENT_PROVIDER_ERROR');
    }

    public function status(string $shopId): array
    {
        $body = $this->call('GET', '/v1/customer/partners/'.rawurlencode($this->partnerId).'/merchant-integrations?tracking_id='.rawurlencode($shopId), null);
        $merchant = $body['merchant_id'] ?? null;
        if (!is_string($merchant) || $merchant === '') {
            return [null, false];
        }

        return [$merchant, ($body['payments_receivable'] ?? false) === true && ($body['primary_email_confirmed'] ?? false) === true];
    }

    /**
     * @param ?array<string, mixed> $json
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $json): array
    {
        if ($this->clientId === '' || $this->clientSecret === '' || $this->partnerId === '') {
            throw new UpstreamError('PayPal is not set up on the platform yet: contact Gnango', 'PAYMENT_UNAVAILABLE', 503);
        }
        $base = rtrim($this->apiUrl, '/');
        $token = Upstream::call($this->http, 'PayPal', 'POST', $base.'/v1/oauth2/token', ['auth_basic' => [$this->clientId, $this->clientSecret], 'body' => ['grant_type' => 'client_credentials']], $this->logger);
        $access = $token['access_token'] ?? null;
        if (!is_string($access) || $access === '') {
            throw new UpstreamError('PayPal refused the platform credentials', 'PAYMENT_PROVIDER_ERROR');
        }

        return Upstream::call($this->http, 'PayPal', $method, $base.$path, ['headers' => ['Authorization' => 'Bearer '.$access]] + ($json === null ? [] : ['json' => $json]), $this->logger);
    }
}
