<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Connect;

use Gnango\Account\Application\AccountProvisioner;
use Gnango\Kernel\Error\UpstreamError;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Creates sign-in accounts in Keycloak (Admin REST API, service account of the `gnango-account` client). */
final readonly class KeycloakProvisioner implements AccountProvisioner
{
    public function __construct(private HttpClientInterface $http, private string $baseUrl, private string $realm, private string $clientId, private string $clientSecret)
    {
    }

    public function enabled(): bool
    {
        return true;
    }

    public function provision(string $email): ?string
    {
        $email = strtolower(trim($email));
        try {
            $token = $this->token();
            $found = $this->admin('GET', '/users?'.http_build_query(['email' => $email, 'exact' => 'true']), $token, null);
            if ($found !== [] && $found !== null) {
                return null;
            }
            $password = self::temporaryPassword();
            $this->admin('POST', '/users', $token, [
                'username' => $email,
                'email' => $email,
                'enabled' => true,
                'emailVerified' => true,
                'requiredActions' => ['UPDATE_PASSWORD'],
                'credentials' => [['type' => 'password', 'value' => $password, 'temporary' => true]],
            ]);

            return $password;
        } catch (ExceptionInterface $e) {
            throw new UpstreamError('the identity server is unreachable: '.$e->getMessage(), 'IDENTITY_UNAVAILABLE');
        }
    }

    /** Random, 16 characters (the realm policy asks for 12+), with at least one lower-case letter, one upper-case letter and one digit. */
    public static function temporaryPassword(int $length = 16): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        do {
            $password = '';
            for ($i = 0; $i < $length; ++$i) {
                $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (preg_match('/\d/', $password) !== 1 || preg_match('/[a-z]/', $password) !== 1 || preg_match('/[A-Z]/', $password) !== 1);

        return $password;
    }

    private function token(): string
    {
        $response = $this->http->request('POST', rtrim($this->baseUrl, '/').'/realms/'.rawurlencode($this->realm).'/protocol/openid-connect/token', [
            'body' => ['grant_type' => 'client_credentials', 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret],
            'timeout' => 15,
        ]);
        $body = $response->toArray(false);
        $token = $body['access_token'] ?? null;
        if ($response->getStatusCode() >= 400 || !is_string($token)) {
            throw new UpstreamError('the identity server refused the service account', 'IDENTITY_UNAVAILABLE');
        }

        return $token;
    }

    /**
     * @param ?array<string, mixed> $json
     *
     * @return ?list<mixed>
     */
    private function admin(string $method, string $path, string $token, ?array $json): ?array
    {
        $response = $this->http->request($method, rtrim($this->baseUrl, '/').'/admin/realms/'.rawurlencode($this->realm).$path, ['auth_bearer' => $token, 'timeout' => 15] + ($json === null ? [] : ['json' => $json]));
        $status = $response->getStatusCode();
        if ($status === 409) {
            return [[]]; // created meanwhile: the account exists
        }
        if ($status >= 400) {
            throw new UpstreamError('the identity server refused the request', 'IDENTITY_UNAVAILABLE');
        }
        $content = $response->getContent(false);
        $decoded = $content === '' ? null : json_decode($content, true);

        return is_array($decoded) ? array_values($decoded) : null;
    }
}
