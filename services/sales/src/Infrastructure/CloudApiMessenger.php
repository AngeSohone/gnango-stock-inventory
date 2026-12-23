<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Kernel\Error\UpstreamError;
use Gnango\Sales\Application\WhatsAppMessenger;
use Gnango\Sales\Application\WhatsAppReplies;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** WhatsApp Business Cloud API (Meta). Not tested against Meta, only against a simulated server. */
final readonly class CloudApiMessenger implements WhatsAppMessenger
{
    public function __construct(
        private HttpClientInterface $http,
        private LoggerInterface $logger,
        private string $phoneNumberId,
        private string $accessToken,
        private string $optInTemplate,
        private string $newsTemplate,
        private string $apiUrl,
    ) {
    }

    public function sendOptIn(string $phone, string $shopName, string $customerId, string $language): string
    {
        $button = static fn (int $index, string $answer): array => [
            'type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $index,
            'parameters' => [['type' => 'payload', 'payload' => $answer.':'.$customerId]],
        ];

        return $this->post([
            'messaging_product' => 'whatsapp',
            'to' => ltrim($phone, '+'),
            'type' => 'template',
            'template' => [
                'name' => $this->optInTemplate,
                'language' => ['code' => $language],
                'components' => [
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => mb_substr($shopName, 0, 60)]]],
                    $button(0, WhatsAppReplies::YES),
                    $button(1, WhatsAppReplies::NO),
                ],
            ],
        ], 'the opt-in message');
    }

    public function sendNews(string $phone, string $shopName, string $productName, string $link, string $language): string
    {
        $text = static fn (string $value): array => ['type' => 'text', 'text' => $value];

        return $this->post([
            'messaging_product' => 'whatsapp',
            'to' => ltrim($phone, '+'),
            'type' => 'template',
            'template' => [
                'name' => $this->newsTemplate,
                'language' => ['code' => $language],
                'components' => [['type' => 'body', 'parameters' => [$text(mb_substr($shopName, 0, 60)), $text(mb_substr($productName, 0, 120)), $text($link)]]],
            ],
        ], 'the news message');
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, string $what): string
    {
        if ($this->phoneNumberId === '' || $this->accessToken === '') {
            throw new UpstreamError('WhatsApp messages are not set up yet', 'WHATSAPP_UNAVAILABLE');
        }
        try {
            $response = $this->http->request('POST', rtrim($this->apiUrl, '/').'/'.$this->phoneNumberId.'/messages', [
                'json' => $body, 'auth_bearer' => $this->accessToken, 'timeout' => 15,
            ]);
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            $this->logger->warning('whatsapp unreachable: '.$e->getMessage());
            throw new UpstreamError('WhatsApp is unreachable: try again', 'WHATSAPP_ERROR');
        }
        $messages = $data['messages'] ?? null;
        $id = is_array($messages) && isset($messages[0]['id']) ? (string) $messages[0]['id'] : '';
        if ($status >= 400 || $id === '') {
            $error = is_array($data['error'] ?? null) ? (string) ($data['error']['message'] ?? '') : '';
            $this->logger->warning("whatsapp refused {$what}: ".mb_substr($error !== '' ? $error : "HTTP {$status}", 0, 200));
            throw new UpstreamError('WhatsApp refused the message', 'WHATSAPP_ERROR');
        }

        return $id;
    }
}
