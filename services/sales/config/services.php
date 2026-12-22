<?php

declare(strict_types=1);

use Gnango\Sales\Application\CustomerRepository;
use Gnango\Sales\Application\ExpenseRepository;
use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Application\Payments\PaymentGateway;
use Gnango\Sales\Application\Payments\PayPalApi;
use Gnango\Sales\Application\ProfileRepository;
use Gnango\Sales\Application\ReviewRepository;
use Gnango\Sales\Application\SequenceRepository;
use Gnango\Sales\Application\VariantRefRepository;
use Gnango\Sales\Infrastructure\DbalCustomerRepository;
use Gnango\Sales\Infrastructure\DbalExpenseRepository;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalPaymentRepository;
use Gnango\Sales\Infrastructure\DbalProfileRepository;
use Gnango\Sales\Infrastructure\DbalReviewRepository;
use Gnango\Sales\Infrastructure\DbalSequenceRepository;
use Gnango\Sales\Infrastructure\DbalVariantRefRepository;
use Gnango\Sales\Infrastructure\InMemoryCustomerRepository;
use Gnango\Sales\Infrastructure\InMemoryExpenseRepository;
use Gnango\Sales\Infrastructure\InMemoryOrderRepository;
use Gnango\Sales\Infrastructure\InMemoryPaymentRepository;
use Gnango\Sales\Infrastructure\InMemoryProfileRepository;
use Gnango\Sales\Infrastructure\InMemoryReviewRepository;
use Gnango\Sales\Infrastructure\InMemorySequenceRepository;
use Gnango\Sales\Infrastructure\InMemoryVariantRefRepository;
use Gnango\Sales\Infrastructure\Payments\FakePaymentGateway;
use Gnango\Sales\Infrastructure\Payments\PayPalGateway;
use Gnango\Sales\Infrastructure\Payments\RoutingGateway;
use Gnango\Sales\Infrastructure\Payments\SpiGateway;
use Gnango\Sales\Infrastructure\Payments\StripeGateway;
use Gnango\Sales\Interfaces\Api\PaymentWebhookController;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Sales\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory; every other environment uses PostgreSQL (DATABASE_URL)
    $test = $container->env() === 'test';
    $services->alias(CustomerRepository::class, $test ? InMemoryCustomerRepository::class : DbalCustomerRepository::class);
    $services->alias(ReviewRepository::class, $test ? InMemoryReviewRepository::class : DbalReviewRepository::class);
    $services->alias(ExpenseRepository::class, $test ? InMemoryExpenseRepository::class : DbalExpenseRepository::class);
    $services->alias(OrderRepository::class, $test ? InMemoryOrderRepository::class : DbalOrderRepository::class);
    $services->alias(ProfileRepository::class, $test ? InMemoryProfileRepository::class : DbalProfileRepository::class)->public();
    $services->alias(SequenceRepository::class, $test ? InMemorySequenceRepository::class : DbalSequenceRepository::class);
    $services->alias(VariantRefRepository::class, $test ? InMemoryVariantRefRepository::class : DbalVariantRefRepository::class)->public();
    $services->alias(PaymentRepository::class, $test ? InMemoryPaymentRepository::class : DbalPaymentRepository::class);

    // online payments: each provider is configured from the environment and simply not offered while its keys are missing
    foreach (['STRIPE_SECRET_KEY', 'STRIPE_WEBHOOK_SECRET', 'PAYPAL_CLIENT_ID', 'PAYPAL_CLIENT_SECRET', 'PAYPAL_WEBHOOK_ID', 'PAYPAL_PARTNER_ATTRIBUTION_ID', 'SPI_API_URL', 'SPI_TOKEN_URL', 'SPI_CLIENT_ID', 'SPI_CLIENT_SECRET', 'SPI_PARTICIPANT_CODE', 'SPI_WEBHOOK_SECRET'] as $name) {
        $container->parameters()->set("env({$name})", '');
    }
    $container->parameters()->set('env(WEB_APP_URL)', 'http://localhost:5173');
    $container->parameters()->set('env(STRIPE_API_URL)', 'https://api.stripe.com');
    $container->parameters()->set('env(PAYPAL_API_URL)', 'https://api-m.paypal.com');
    $services->set(PaymentWebhookController::class)->arg('$stripeSecret', '%env(STRIPE_WEBHOOK_SECRET)%')->arg('$spiSecret', '%env(SPI_WEBHOOK_SECRET)%');
    if ($test) {
        $services->set(FakePaymentGateway::class)->public();
        $services->alias(PaymentGateway::class, FakePaymentGateway::class);
        $services->alias(PayPalApi::class, FakePaymentGateway::class);

        return;
    }
    $services->set(HttpClientInterface::class)->factory([HttpClient::class, 'create']);
    $services->set(StripeGateway::class)->arg('$secretKey', '%env(STRIPE_SECRET_KEY)%')->arg('$webAppUrl', '%env(WEB_APP_URL)%')->arg('$apiUrl', '%env(STRIPE_API_URL)%');
    $services->set(PayPalGateway::class)->arg('$clientId', '%env(PAYPAL_CLIENT_ID)%')->arg('$clientSecret', '%env(PAYPAL_CLIENT_SECRET)%')->arg('$webAppUrl', '%env(WEB_APP_URL)%')
        ->arg('$webhookId', '%env(PAYPAL_WEBHOOK_ID)%')->arg('$apiUrl', '%env(PAYPAL_API_URL)%')->arg('$attributionId', '%env(PAYPAL_PARTNER_ATTRIBUTION_ID)%');
    $services->set(SpiGateway::class)->arg('$apiUrl', '%env(SPI_API_URL)%')->arg('$tokenUrl', '%env(SPI_TOKEN_URL)%')->arg('$clientId', '%env(SPI_CLIENT_ID)%')
        ->arg('$clientSecret', '%env(SPI_CLIENT_SECRET)%')->arg('$participantCode', '%env(SPI_PARTICIPANT_CODE)%');
    $services->set(RoutingGateway::class)->arg('$gateways', [service(StripeGateway::class), service(PayPalGateway::class), service(SpiGateway::class)]);
    $services->alias(PaymentGateway::class, RoutingGateway::class);
    $services->alias(PayPalApi::class, PayPalGateway::class);
};
