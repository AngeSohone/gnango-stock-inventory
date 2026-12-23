<?php

declare(strict_types=1);

use Gnango\Sales\Application\AvailabilityRepository;
use Gnango\Sales\Application\CategoryRepository;
use Gnango\Sales\Application\CustomerRepository;
use Gnango\Sales\Application\ExpenseRepository;
use Gnango\Sales\Application\IdempotencyStore;
use Gnango\Sales\Application\InviteReviewers;
use Gnango\Sales\Application\News;
use Gnango\Sales\Application\OnOrderEmail;
use Gnango\Sales\Application\OrderMailer;
use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Application\Payments;
use Gnango\Sales\Application\Payments\PaymentGateway;
use Gnango\Sales\Application\Payments\PayPalApi;
use Gnango\Sales\Application\ProductRepository;
use Gnango\Sales\Application\ReceiptRenderer;
use Gnango\Sales\Application\ReviewRepository;
use Gnango\Sales\Application\SaleRepository;
use Gnango\Sales\Application\SequenceRepository;
use Gnango\Sales\Application\ShopRepository;
use Gnango\Sales\Application\WhatsAppMessenger;
use Gnango\Sales\Infrastructure\CloudApiMessenger;
use Gnango\Sales\Infrastructure\DbalAvailabilityRepository;
use Gnango\Sales\Infrastructure\DbalCategoryRepository;
use Gnango\Sales\Infrastructure\DbalCustomerRepository;
use Gnango\Sales\Infrastructure\DbalExpenseRepository;
use Gnango\Sales\Infrastructure\DbalIdempotencyStore;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalPaymentRepository;
use Gnango\Sales\Infrastructure\DbalProductRepository;
use Gnango\Sales\Infrastructure\DbalReviewRepository;
use Gnango\Sales\Infrastructure\DbalSaleRepository;
use Gnango\Sales\Infrastructure\DbalSequenceRepository;
use Gnango\Sales\Infrastructure\DbalShopRepository;
use Gnango\Sales\Infrastructure\InMemoryAvailabilityRepository;
use Gnango\Sales\Infrastructure\InMemoryCategoryRepository;
use Gnango\Sales\Infrastructure\InMemoryCustomerRepository;
use Gnango\Sales\Infrastructure\InMemoryExpenseRepository;
use Gnango\Sales\Infrastructure\InMemoryIdempotencyStore;
use Gnango\Sales\Infrastructure\InMemoryOrderRepository;
use Gnango\Sales\Infrastructure\InMemoryPaymentRepository;
use Gnango\Sales\Infrastructure\InMemoryProductRepository;
use Gnango\Sales\Infrastructure\InMemoryReviewRepository;
use Gnango\Sales\Infrastructure\InMemorySaleRepository;
use Gnango\Sales\Infrastructure\InMemorySequenceRepository;
use Gnango\Sales\Infrastructure\InMemoryShopRepository;
use Gnango\Sales\Infrastructure\OrderMailerFactory;
use Gnango\Sales\Infrastructure\Payments\FakePaymentGateway;
use Gnango\Sales\Infrastructure\Payments\PaymentGatewayFactory;
use Gnango\Sales\Infrastructure\Payments\PayPalGateway;
use Gnango\Sales\Infrastructure\Payments\RoutingGateway;
use Gnango\Sales\Infrastructure\Payments\SandboxPaymentGateway;
use Gnango\Sales\Infrastructure\Payments\SpiGateway;
use Gnango\Sales\Infrastructure\Payments\StripeGateway;
use Gnango\Sales\Infrastructure\PdfReceipts;
use Gnango\Sales\Infrastructure\RecordingOrderMailer;
use Gnango\Sales\Infrastructure\SandboxMessenger;
use Gnango\Sales\Interfaces\Api\PaymentWebhookController;
use Gnango\Sales\Interfaces\Api\PublicController;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Sales\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory; every other environment uses PostgreSQL (DATABASE_URL)
    $test = $container->env() === 'test';
    $repositories = [
        ShopRepository::class => [InMemoryShopRepository::class, DbalShopRepository::class],
        ProductRepository::class => [InMemoryProductRepository::class, DbalProductRepository::class],
        CategoryRepository::class => [InMemoryCategoryRepository::class, DbalCategoryRepository::class],
        AvailabilityRepository::class => [InMemoryAvailabilityRepository::class, DbalAvailabilityRepository::class],
        CustomerRepository::class => [InMemoryCustomerRepository::class, DbalCustomerRepository::class],
        OrderRepository::class => [InMemoryOrderRepository::class, DbalOrderRepository::class],
        PaymentRepository::class => [InMemoryPaymentRepository::class, DbalPaymentRepository::class],
        SaleRepository::class => [InMemorySaleRepository::class, DbalSaleRepository::class],
        ReviewRepository::class => [InMemoryReviewRepository::class, DbalReviewRepository::class],
        ExpenseRepository::class => [InMemoryExpenseRepository::class, DbalExpenseRepository::class],
        SequenceRepository::class => [InMemorySequenceRepository::class, DbalSequenceRepository::class],
        IdempotencyStore::class => [InMemoryIdempotencyStore::class, DbalIdempotencyStore::class],
    ];
    foreach ($repositories as $port => [$memory, $dbal]) {
        $alias = $services->alias($port, $test ? $memory : $dbal);
        if ($test) {
            $alias->public(); // the tests set up the projections directly
        }
    }
    $services->alias(ReceiptRenderer::class, PdfReceipts::class);

    // settings, from the environment (every one has a default so a service starts without them)
    foreach (['STRIPE_SECRET_KEY', 'STRIPE_WEBHOOK_SECRET', 'PAYPAL_CLIENT_ID', 'PAYPAL_CLIENT_SECRET', 'PAYPAL_WEBHOOK_ID', 'PAYPAL_PARTNER_ATTRIBUTION_ID', 'SPI_API_URL', 'SPI_TOKEN_URL', 'SPI_CLIENT_ID', 'SPI_CLIENT_SECRET', 'SPI_PARTICIPANT_CODE', 'SPI_WEBHOOK_SECRET',
        'SHOP_URL_TEMPLATE', 'SHOP_DOMAIN', 'PUBLIC_API_URL', 'WHATSAPP_PHONE_NUMBER_ID', 'WHATSAPP_ACCESS_TOKEN', 'WHATSAPP_APP_SECRET', 'WHATSAPP_VERIFY_TOKEN', 'SMTP_HOST', 'SMTP_USERNAME', 'SMTP_PASSWORD'] as $name) {
        $container->parameters()->set("env({$name})", '');
    }
    $container->parameters()->set('env(WEB_APP_URL)', 'http://localhost:5173');
    $container->parameters()->set('env(STRIPE_API_URL)', 'https://api.stripe.com');
    $container->parameters()->set('env(PAYPAL_API_URL)', 'https://api-m.paypal.com');
    $container->parameters()->set('env(PAYMENTS_SANDBOX)', $test ? '1' : '0');
    $container->parameters()->set('env(WHATSAPP_OPTIN_TEMPLATE)', 'gnango_optin');
    $container->parameters()->set('env(WHATSAPP_NEWS_TEMPLATE)', 'gnango_news');
    $container->parameters()->set('env(WHATSAPP_API_URL)', 'https://graph.facebook.com/v21.0');
    $container->parameters()->set('env(SMTP_PORT)', '587');
    $container->parameters()->set('env(SMTP_SENDER)', 'Gnango <no-reply@gnango.app>');
    $container->parameters()->set('env(SMTP_SECURITY)', 'starttls');

    $services->set(PaymentWebhookController::class)
        ->arg('$stripeSecret', '%env(STRIPE_WEBHOOK_SECRET)%')->arg('$spiSecret', '%env(SPI_WEBHOOK_SECRET)%')
        ->arg('$whatsappAppSecret', '%env(WHATSAPP_APP_SECRET)%')->arg('$whatsappVerifyToken', '%env(WHATSAPP_VERIFY_TOKEN)%');
    $services->set(PublicController::class)
        ->arg('$sandbox', '%env(bool:PAYMENTS_SANDBOX)%')->arg('$webAppUrl', '%env(WEB_APP_URL)%')->arg('$shopUrlTemplate', '%env(SHOP_URL_TEMPLATE)%')->arg('$shopDomain', '%env(SHOP_DOMAIN)%');
    $services->set(Payments::class)->arg('$webAppUrl', '%env(WEB_APP_URL)%');
    $services->set(News::class)->arg('$publicApiUrl', '%env(PUBLIC_API_URL)%')->arg('$webAppUrl', '%env(WEB_APP_URL)%');
    $services->set(OnOrderEmail::class)->arg('$webAppUrl', '%env(WEB_APP_URL)%');
    $services->set(InviteReviewers::class)->arg('$webAppUrl', '%env(WEB_APP_URL)%');

    if ($test) {
        $services->set(FakePaymentGateway::class)->public();
        $services->alias(PaymentGateway::class, FakePaymentGateway::class);
        $services->alias(PayPalApi::class, FakePaymentGateway::class);
        $services->set(SandboxMessenger::class)->public();
        $services->alias(WhatsAppMessenger::class, SandboxMessenger::class);
        $services->set(RecordingOrderMailer::class)->public();
        $services->alias(OrderMailer::class, RecordingOrderMailer::class);

        return;
    }
    $services->set(HttpClientInterface::class)->factory([HttpClient::class, 'create']);
    $services->set(CloudApiMessenger::class)
        ->arg('$phoneNumberId', '%env(WHATSAPP_PHONE_NUMBER_ID)%')->arg('$accessToken', '%env(WHATSAPP_ACCESS_TOKEN)%')
        ->arg('$optInTemplate', '%env(WHATSAPP_OPTIN_TEMPLATE)%')->arg('$newsTemplate', '%env(WHATSAPP_NEWS_TEMPLATE)%')->arg('$apiUrl', '%env(WHATSAPP_API_URL)%');
    $services->alias(WhatsAppMessenger::class, CloudApiMessenger::class);
    $services->set(OrderMailer::class)->factory([OrderMailerFactory::class, 'create'])
        ->args(['%env(SMTP_HOST)%', '%env(int:SMTP_PORT)%', '%env(SMTP_USERNAME)%', '%env(SMTP_PASSWORD)%', '%env(SMTP_SENDER)%', '%env(SMTP_SECURITY)%', service('logger')]);

    // online payments: each provider is configured from the environment and simply not offered while its keys are missing
    $services->set(StripeGateway::class)->arg('$secretKey', '%env(STRIPE_SECRET_KEY)%')->arg('$webAppUrl', '%env(WEB_APP_URL)%')->arg('$apiUrl', '%env(STRIPE_API_URL)%');
    $services->set(PayPalGateway::class)->arg('$clientId', '%env(PAYPAL_CLIENT_ID)%')->arg('$clientSecret', '%env(PAYPAL_CLIENT_SECRET)%')->arg('$webAppUrl', '%env(WEB_APP_URL)%')
        ->arg('$webhookId', '%env(PAYPAL_WEBHOOK_ID)%')->arg('$apiUrl', '%env(PAYPAL_API_URL)%')->arg('$attributionId', '%env(PAYPAL_PARTNER_ATTRIBUTION_ID)%');
    $services->set(SpiGateway::class)->arg('$apiUrl', '%env(SPI_API_URL)%')->arg('$tokenUrl', '%env(SPI_TOKEN_URL)%')->arg('$clientId', '%env(SPI_CLIENT_ID)%')
        ->arg('$clientSecret', '%env(SPI_CLIENT_SECRET)%')->arg('$participantCode', '%env(SPI_PARTICIPANT_CODE)%');
    $services->set(RoutingGateway::class)->arg('$gateways', [service(StripeGateway::class), service(PayPalGateway::class), service(SpiGateway::class)]);
    $services->set(SandboxPaymentGateway::class)->arg('$webAppUrl', '%env(WEB_APP_URL)%');
    // PAYMENTS_SANDBOX (dev only: it confirms payments without money) replaces the real providers with the sandbox checkout
    $services->set(PaymentGateway::class)->factory([PaymentGatewayFactory::class, 'create'])
        ->args(['%env(bool:PAYMENTS_SANDBOX)%', service(SandboxPaymentGateway::class), service(RoutingGateway::class)]);
    $services->alias(PayPalApi::class, PayPalGateway::class);
};
