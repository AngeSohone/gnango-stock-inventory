<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Clock\Clock;
use Gnango\Sales\Application\Payments\HandlePayPalEvent;
use Gnango\Sales\Application\Payments\HandleSpiNotification;
use Gnango\Sales\Application\Payments\HandleStripeEvent;
use Gnango\Sales\Application\Payments\PayPalApi;
use Gnango\Sales\Domain\WebhookRejected;
use Gnango\Sales\Infrastructure\Payments\SpiNotification;
use Gnango\Sales\Infrastructure\Payments\StripeSignature;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What the providers call (never the browser): each one is authenticated first, then checked against what we created.
 * Any outcome of an authenticated event is a 200, so the provider stops retrying.
 */
#[AsController]
#[Route('/api/v1/public/webhooks')]
final readonly class PaymentWebhookController
{
    public function __construct(
        private HandleStripeEvent $stripe,
        private HandlePayPalEvent $paypal,
        private HandleSpiNotification $spi,
        private PayPalApi $paypalApi,
        private Clock $clock,
        private string $stripeSecret,
        private string $spiSecret,
    ) {
    }

    #[Route('/stripe', methods: ['POST'])]
    public function stripe(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        if (!StripeSignature::verify($payload, (string) $request->headers->get('Stripe-Signature'), $this->stripeSecret, $this->clock->now()->getTimestamp())) {
            throw new WebhookRejected('invalid signature');
        }

        return new JsonResponse(['result' => ($this->stripe)(self::decode($payload))]);
    }

    #[Route('/paypal', methods: ['POST'])]
    public function paypal(Request $request): JsonResponse
    {
        $event = self::decode($request->getContent());
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }
        if (!$this->paypalApi->verifyWebhook($headers, $event)) {
            throw new WebhookRejected('invalid signature');
        }

        return new JsonResponse(['result' => ($this->paypal)($event)]);
    }

    #[Route('/spi', methods: ['POST'])]
    public function spi(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        if (!SpiNotification::verify($payload, (string) $request->headers->get(SpiNotification::SIGNATURE_HEADER), $this->spiSecret)) {
            throw new WebhookRejected('invalid signature');
        }

        return new JsonResponse(['result' => ($this->spi)(self::decode($payload))]);
    }

    /** @return array<string, mixed> */
    private static function decode(string $payload): array
    {
        $data = json_decode($payload, true);

        return is_array($data) ? $data : throw new WebhookRejected('the body is not JSON');
    }
}
