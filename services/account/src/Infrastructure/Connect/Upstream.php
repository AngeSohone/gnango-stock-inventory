<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Connect;

use Gnango\Kernel\Error\UpstreamError;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** One call to a provider: the JSON body of a successful answer. Network failures and refusals become an UpstreamError. */
final class Upstream
{
    /**
     * @param array<string, mixed> $options Symfony HttpClient options
     *
     * @return array<string, mixed>
     */
    public static function call(HttpClientInterface $client, string $provider, string $method, string $url, array $options, ?LoggerInterface $logger = null): array
    {
        try {
            $response = $client->request($method, $url, $options + ['timeout' => 15]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            $logger?->warning("{$provider} unreachable: ".$e->getMessage());
            throw new UpstreamError("{$provider} is unreachable: try again", 'PAYMENT_PROVIDER_ERROR');
        }
        $body = json_decode($content, true);
        if ($status >= 400 || !is_array($body)) {
            $logger?->warning("{$provider} refused {$method} {$url}: {$status}");
            throw new UpstreamError("{$provider} refused the request", 'PAYMENT_PROVIDER_ERROR');
        }

        return $body;
    }
}
