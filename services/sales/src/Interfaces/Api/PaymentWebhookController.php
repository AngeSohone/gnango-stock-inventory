<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Sales\Application\Payments\HandlePayPalEvent;
use Gnango\Sales\Application\Payments\HandleSpiNotification;
use Gnango\Sales\Application\Payments\HandleStripeEvent;
use Gnango\Sales\Application\Payments\PayPalApi;
use Gnango\Sales\Application\WhatsAppConsents;
use Gnango\Sales\Application\WhatsAppReplies;
use Gnango\Sales\Infrastructure\Payments\SpiNotification;
use Gnango\Sales\Infrastructure\Payments\StripeSignature;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What the providers call (never the browser): each one is authenticated first, then checked against what we created. Any outcome of
 * an authenticated event is a 200, so the provider stops retrying. A provider that is not configured is a 404.
 */
#[AsController]
#[Route('/api/v1/public/webhooks')]
final readonly class PaymentWebhookController
{
    private const MAX_BODY = 1_000_000;

    public function __construct(
        private HandleStripeEvent $stripe,
        private HandlePayPalEvent $paypal,
        private HandleSpiNotification $spi,
        private PayPalApi $paypalApi,
        private WhatsAppConsents $consents,
        private Clock $clock,
        private string $stripeSecret,
        private string $spiSecret,
        private string $whatsappAppSecret,
        private string $whatsappVerifyToken,
    ) {
    }

    #[Route('/stripe', methods: ['POST'])]
    public function stripe(Request $request): JsonResponse
    {
        if ($this->stripeSecret === '') {
            throw new NotFound('not found');
        }
        $payload = $request->getContent();
        if (strlen($payload) > self::MAX_BODY || !StripeSignature::verify($payload, (string) $request->headers->get('Stripe-Signature'), $this->stripeSecret, $this->clock->now()->getTimestamp())) {
            return self::refused('invalid signature');
        }

        return ($event = self::decode($payload)) === null ? self::refused('invalid payload') : self::received(($this->stripe)($event));
    }

    #[Route('/paypal', methods: ['POST'])]
    public function paypal(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        if (strlen($payload) > self::MAX_BODY || ($event = self::decode($payload)) === null) {
            return self::refused('invalid payload');
        }
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }
        if (!$this->paypalApi->verifyWebhook($headers, $event)) {
            return self::refused('invalid signature');
        }

        return self::received(($this->paypal)($event));
    }

    #[Route('/spi', methods: ['POST'])]
    public function spi(Request $request): JsonResponse
    {
        if ($this->spiSecret === '') {
            throw new NotFound('not found');
        }
        $payload = $request->getContent();
        if (strlen($payload) > self::MAX_BODY || !SpiNotification::verify($payload, (string) $request->headers->get(SpiNotification::SIGNATURE_HEADER), $this->spiSecret)) {
            return self::refused('invalid signature');
        }

        return ($event = self::decode($payload)) === null ? self::refused('invalid payload') : self::received(($this->spi)($event));
    }

    /** Meta's handshake when the WhatsApp webhook is registered. */
    #[Route('/whatsapp', methods: ['GET'])]
    public function whatsappHandshake(Request $request): Response
    {
        $token = (string) $request->query->get('hub_verify_token', $request->query->get('hub.verify_token', ''));
        $mode = (string) $request->query->get('hub_mode', $request->query->get('hub.mode', ''));
        if ($this->whatsappVerifyToken === '' || $mode !== 'subscribe' || !hash_equals($this->whatsappVerifyToken, $token)) {
            throw new NotFound('not found');
        }

        return new Response((string) $request->query->get('hub_challenge', $request->query->get('hub.challenge', '')), 200, ['Content-Type' => 'text/plain']);
    }

    /** The customers' answers (opt-in yes / no, STOP): signed with the app secret. */
    #[Route('/whatsapp', methods: ['POST'])]
    public function whatsapp(Request $request): JsonResponse
    {
        if ($this->whatsappAppSecret === '') {
            throw new NotFound('not found');
        }
        $payload = $request->getContent();
        if (strlen($payload) > self::MAX_BODY || !WhatsAppReplies::verify($payload, (string) $request->headers->get('X-Hub-Signature-256'), $this->whatsappAppSecret)) {
            return self::refused('invalid signature');
        }
        $body = self::decode($payload);
        if ($body === null) {
            return self::refused('invalid payload');
        }

        return new JsonResponse(['received' => true, 'applied' => $this->consents->handleReplies(WhatsAppReplies::parse($body))]);
    }

    /** @return ?array<string, mixed> */
    private static function decode(string $payload): ?array
    {
        $data = json_decode($payload, true);

        return is_array($data) && !array_is_list($data) ? $data : null;
    }

    private static function received(string $outcome): JsonResponse
    {
        return new JsonResponse(['received' => true, 'outcome' => $outcome]);
    }

    private static function refused(string $error): JsonResponse
    {
        return new JsonResponse(['error' => $error], 400);
    }
}
