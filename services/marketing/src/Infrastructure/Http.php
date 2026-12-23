<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\ChannelUnavailable;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** One call to a network: the status and the JSON body (empty when it is not JSON). A network failure is a ChannelUnavailable. */
final class Http
{
    /**
     * @param array<string, mixed> $options Symfony HttpClient options
     *
     * @return array{int, array<mixed>}
     */
    public static function send(HttpClientInterface $client, string $method, string $url, array $options, string $service): array
    {
        try {
            $response = $client->request($method, $url, $options + ['timeout' => 20]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new ChannelUnavailable("{$service} is unreachable: ".(new \ReflectionClass($e))->getShortName());
        }
        $body = json_decode($content, true);

        return [$status, is_array($body) ? $body : []];
    }
}
