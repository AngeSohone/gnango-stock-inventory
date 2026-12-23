<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests;

use Gnango\Sales\Interfaces\Api\AnalyticsController;
use Gnango\Sales\Interfaces\Api\CustomerController;
use Gnango\Sales\Interfaces\Api\OrderController;
use Gnango\Sales\Interfaces\Api\PaymentWebhookController;
use Gnango\Sales\Interfaces\Api\PublicController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;

/** The PHP sales API offers exactly the routes of the Python service's OpenAPI contract (plus its hidden webhooks and domain check). */
final class RouteParityTest extends TestCase
{
    /** @return list<string> "METHOD /path" with every {parameter} written {} */
    private function routes(): array
    {
        $found = [];
        foreach ([AnalyticsController::class, CustomerController::class, OrderController::class, PaymentWebhookController::class, PublicController::class] as $controller) {
            $class = new \ReflectionClass($controller);
            $prefix = ($class->getAttributes(Route::class)[0] ?? null)?->newInstance()->getPath() ?? '';
            foreach ($class->getMethods() as $method) {
                foreach ($method->getAttributes(Route::class) as $attribute) {
                    $route = $attribute->newInstance();
                    foreach ($route->getMethods() as $verb) {
                        $found[] = $verb.' '.preg_replace('/\{[A-Za-z_]+\}/', '{}', $prefix.$route->getPath());
                    }
                }
            }
        }
        sort($found);

        return $found;
    }

    public function testTheRoutesAreTheContractsRoutes(): void
    {
        $expected = [
            'DELETE /api/v1/expenses/{}',
            'GET /api/v1/admin/customers',
            'GET /api/v1/admin/customers/{}',
            'GET /api/v1/analytics',
            'GET /api/v1/analytics/customers',
            'GET /api/v1/analytics/monthly',
            'GET /api/v1/customers',
            'GET /api/v1/customers/{}',
            'GET /api/v1/expenses',
            'GET /api/v1/orders',
            'GET /api/v1/orders/{}',
            'GET /api/v1/payments',
            'GET /api/v1/public/deliveries/{}',
            'GET /api/v1/public/deliveries/{}/qr.svg',
            'GET /api/v1/public/orders/{}',
            'GET /api/v1/public/orders/{}/qr.svg',
            'GET /api/v1/public/orders/{}/reviews',
            'GET /api/v1/public/payments/{}/qr.svg',
            'GET /api/v1/public/receipts/{}',
            'GET /api/v1/public/receipts/{}/pdf',
            'GET /api/v1/public/share/{}',
            'GET /api/v1/public/share/{}/{}',
            'GET /api/v1/public/shop-domains/ask',
            'GET /api/v1/public/shops/by-slug/{}',
            'GET /api/v1/public/shops/{}/catalog',
            'GET /api/v1/public/shops/{}/catalog/qr.svg',
            'GET /api/v1/public/shops/{}/products/{}',
            'GET /api/v1/public/shops/{}/products/{}/qr.svg',
            'GET /api/v1/public/shops/{}/products/{}/reviews',
            'GET /api/v1/public/shops/{}/reviews',
            'GET /api/v1/public/webhooks/whatsapp',
            'GET /api/v1/reviews',
            'GET /api/v1/sales',
            'GET /api/v1/sales/{}',
            'GET /api/v1/whatsapp/news/audience',
            'PATCH /api/v1/customers/{}',
            'PATCH /api/v1/reviews/{}',
            'POST /api/v1/customers',
            'POST /api/v1/customers/{}/whatsapp-consent/request',
            'POST /api/v1/expenses',
            'POST /api/v1/orders/{}/cancel',
            'POST /api/v1/orders/{}/confirm-payment',
            'POST /api/v1/orders/{}/courier/settled',
            'POST /api/v1/public/deliveries/{}/delivered',
            'POST /api/v1/public/orders/{}/payments',
            'POST /api/v1/public/payments/{}/sandbox',
            'POST /api/v1/public/shops/{}/orders',
            'POST /api/v1/public/webhooks/paypal',
            'POST /api/v1/public/webhooks/spi',
            'POST /api/v1/public/webhooks/stripe',
            'POST /api/v1/public/webhooks/whatsapp',
            'POST /api/v1/sales',
            'POST /api/v1/sales/checkout',
            'POST /api/v1/whatsapp/news',
            'PUT /api/v1/customers/{}/whatsapp-consent',
            'PUT /api/v1/orders/{}/courier',
            'PUT /api/v1/orders/{}/shipment',
            'PUT /api/v1/public/orders/{}/reviews/{}',
            'PUT /api/v1/public/orders/{}/shop-review',
        ];
        self::assertSame($expected, $this->routes());
    }
}
