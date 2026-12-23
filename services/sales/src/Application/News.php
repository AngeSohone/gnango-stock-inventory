<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\UpstreamError;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\SalesError;
use Psr\Log\LoggerInterface;

/**
 * The shop announces a product on WhatsApp, directly, to the customers who said yes. Only a customer whose consent is `granted`
 * receives it, each message is a Meta-approved template, and only owners publish. Messages go out one by one: a customer whose message
 * fails does not stop the others.
 */
final readonly class News
{
    public const MAX_RECIPIENTS = 500; // one announcement; beyond that, Meta's sending limits are the next wall

    public function __construct(
        private CustomerRepository $customers,
        private ShopRepository $shops,
        private ProductRepository $products,
        private WhatsAppMessenger $messenger,
        private UnitOfWork $unitOfWork,
        private LoggerInterface $logger,
        private string $publicApiUrl,
        private string $webAppUrl,
    ) {
    }

    public function audience(Actor $actor): int
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, fn (): int => count($this->customers->withWhatsAppConsent($shopId, self::MAX_RECIPIENTS)));
    }

    /** @return array{audience: int, sent: int, failed: int} */
    public function send(Actor $actor, string $productId): array
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();
        [$shop, $product, $recipients] = $this->unitOfWork->transactional($shopId, function () use ($shopId, $productId): array {
            $shop = $this->shops->get($shopId);
            $product = $this->products->get($shopId, $productId);
            if ($shop === null || $product === null) {
                throw new NotFound('product not found');
            }
            if (!$product->active) {
                throw new SalesError('this product is not for sale', 'PRODUCT_INACTIVE');
            }

            return [$shop, $product, $this->customers->withWhatsAppConsent($shopId, self::MAX_RECIPIENTS)];
        });
        $link = $this->publicApiUrl !== ''
            ? rtrim($this->publicApiUrl, '/')."/api/v1/public/share/{$shopId}/{$productId}?ch=whatsapp" // the share page carries the preview card
            : rtrim($this->webAppUrl, '/')."/p/{$shopId}/{$productId}?ch=whatsapp";
        $language = in_array($shop->country, WhatsAppConsents::ENGLISH, true) ? 'en' : 'fr';
        $sent = $failed = 0;
        foreach ($recipients as $customer) {
            try {
                $this->messenger->sendNews($customer->phone, $shop->name, $product->name, $link, $language);
                ++$sent;
            } catch (UpstreamError $e) {
                if ($e->code() === 'WHATSAPP_UNAVAILABLE') {
                    throw $e; // not set up at all: tell the owner instead of counting every customer as failed
                }
                ++$failed;
                $this->logger->warning("news to customer {$customer->id} not sent: ".$e->getMessage());
            }
        }

        return ['audience' => count($recipients), 'sent' => $sent, 'failed' => $failed];
    }
}
