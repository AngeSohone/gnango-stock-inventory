<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure\Payments;

use Gnango\Sales\Domain\PaymentProviderError;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** One call to a provider: the status and the JSON body (empty when it is not JSON). Network failures become a PaymentProviderError. */
final class Http
{
    /**
     * @param array<string, mixed> $options Symfony HttpClient options (headers, body, json, auth_basic...)
     *
     * @return array{int, array<string, mixed>}
     */
    public static function send(HttpClientInterface $client, string $method, string $url, array $options, string $unreachable): array
    {
        try {
            $response = $client->request($method, $url, $options + ['timeout' => 15]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface) {
            throw new PaymentProviderError($unreachable);
        }
        $body = json_decode($content, true);

        return [$status, is_array($body) ? $body : []];
    }
}
