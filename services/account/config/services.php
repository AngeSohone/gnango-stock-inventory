<?php

declare(strict_types=1);

use Gnango\Account\Application\AccountProvisioner;
use Gnango\Account\Application\Billing;
use Gnango\Account\Application\CreateShop;
use Gnango\Account\Application\IntegrationRepository;
use Gnango\Account\Application\InvitationRepository;
use Gnango\Account\Application\InviteMember;
use Gnango\Account\Application\Mailer;
use Gnango\Account\Application\PayoutAccounts;
use Gnango\Account\Application\PayPalOnboarding;
use Gnango\Account\Application\PlanCatalogue;
use Gnango\Account\Application\PlanPaymentGateway;
use Gnango\Account\Application\PlatformShops;
use Gnango\Account\Application\Portfolio;
use Gnango\Account\Application\SecretBox;
use Gnango\Account\Application\ShopRepository;
use Gnango\Account\Application\StripeOnboarding;
use Gnango\Account\Application\SubscriptionPaymentRepository;
use Gnango\Account\Infrastructure\Connect\FakeConnect;
use Gnango\Account\Infrastructure\Connect\FakeProvisioner;
use Gnango\Account\Infrastructure\Connect\PayPalConnect;
use Gnango\Account\Infrastructure\Connect\ProvisionerFactory;
use Gnango\Account\Infrastructure\Connect\StripeConnect;
use Gnango\Account\Infrastructure\DbalIntegrationRepository;
use Gnango\Account\Infrastructure\DbalInvitationRepository;
use Gnango\Account\Infrastructure\DbalPlanCatalogue;
use Gnango\Account\Infrastructure\DbalShopRepository;
use Gnango\Account\Infrastructure\DbalSubscriptionPaymentRepository;
use Gnango\Account\Infrastructure\InMemoryIntegrationRepository;
use Gnango\Account\Infrastructure\InMemoryInvitationRepository;
use Gnango\Account\Infrastructure\InMemoryPlanCatalogue;
use Gnango\Account\Infrastructure\InMemoryShopRepository;
use Gnango\Account\Infrastructure\InMemorySubscriptionPaymentRepository;
use Gnango\Account\Infrastructure\Mail\MailerFactory;
use Gnango\Account\Infrastructure\Mail\RecordingMailer;
use Gnango\Account\Infrastructure\NoPlanGateway;
use Gnango\Account\Infrastructure\SandboxPlanGateway;
use Gnango\Account\Infrastructure\SecretBoxFactory;
use Gnango\Account\Interfaces\Api\MeController;
use Gnango\Account\Interfaces\Api\PortfolioController;
use Gnango\Account\Interfaces\Api\ProfileController;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Account\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory; every other environment uses PostgreSQL (DATABASE_URL)
    $services->alias(ShopRepository::class, $container->env() === 'test' ? InMemoryShopRepository::class : DbalShopRepository::class);
    $services->alias(InvitationRepository::class, $container->env() === 'test' ? InMemoryInvitationRepository::class : DbalInvitationRepository::class);

    $container->parameters()->set('env(SELF_SERVICE_SHOPS)', 'false');
    $container->parameters()->set('env(INVITATION_TTL_DAYS)', '7');
    $container->parameters()->set('env(WEB_APP_URL)', 'http://localhost:5173');
    $container->parameters()->set('env(MIN_SUPPORTED_APP_VERSION)', '0.1.0');
    $services->set(CreateShop::class)->arg('$selfService', '%env(bool:SELF_SERVICE_SHOPS)%');
    $services->set(InviteMember::class)->arg('$ttlDays', '%env(int:INVITATION_TTL_DAYS)%');
    $services->set(ProfileController::class)->arg('$webAppUrl', '%env(WEB_APP_URL)%');
    $services->set(MeController::class)->arg('$minSupportedAppVersion', '%env(MIN_SUPPORTED_APP_VERSION)%');
    $test = $container->env() === 'test';
    $services->alias(PlanCatalogue::class, $test ? InMemoryPlanCatalogue::class : DbalPlanCatalogue::class);
    $services->alias(SubscriptionPaymentRepository::class, $test ? InMemorySubscriptionPaymentRepository::class : DbalSubscriptionPaymentRepository::class);
    // paying the plan online: the sandbox page exists in development only; with no provider configured the owner contacts Gnango
    $container->parameters()->set('env(PAYMENTS_SANDBOX)', 'false');
    $services->set(Billing::class)->arg('$sandbox', '%env(bool:PAYMENTS_SANDBOX)%');
    $services->set(SandboxPlanGateway::class)->arg('$webAppUrl', '%env(WEB_APP_URL)%')->arg('$enabled', '%env(bool:PAYMENTS_SANDBOX)%');
    $services->alias(PlanPaymentGateway::class, $container->env() === 'prod' ? NoPlanGateway::class : SandboxPlanGateway::class);

    // payout accounts, integrations and mail
    $container->parameters()->set('env(INTEGRATIONS_ENCRYPTION_KEYS)', '');
    foreach (['SMTP_HOST', 'SMTP_USERNAME', 'SMTP_PASSWORD', 'STRIPE_SECRET_KEY', 'PAYPAL_CLIENT_ID', 'PAYPAL_CLIENT_SECRET', 'PAYPAL_PARTNER_ID', 'KEYCLOAK_URL', 'KEYCLOAK_ADMIN_CLIENT_SECRET'] as $name) {
        $container->parameters()->set("env({$name})", '');
    }
    $container->parameters()->set('env(SMTP_PORT)', '587');
    $container->parameters()->set('env(SMTP_SENDER)', 'Gnango <no-reply@gnango.app>');
    $container->parameters()->set('env(SMTP_SECURITY)', 'starttls');
    $container->parameters()->set('env(STRIPE_API_URL)', 'https://api.stripe.com');
    $container->parameters()->set('env(PAYPAL_API_URL)', 'https://api-m.paypal.com');
    $container->parameters()->set('env(KEYCLOAK_REALM)', 'gnango');
    $container->parameters()->set('env(KEYCLOAK_ADMIN_CLIENT_ID)', 'gnango-account');
    $services->alias(IntegrationRepository::class, $test ? InMemoryIntegrationRepository::class : DbalIntegrationRepository::class);
    $services->set(SecretBox::class)->factory([SecretBoxFactory::class, 'create'])->args(['%env(INTEGRATIONS_ENCRYPTION_KEYS)%', $container->env()]);
    // platform administration: shops opened for owners (invitation e-mail), private portfolio links
    $container->parameters()->set('env(PORTFOLIO_LINK_SECRET)', $container->env() === 'prod' ? '' : 'dev-only-portfolio-link-secret-do-not-use-in-prod');
    $container->parameters()->set('env(PORTFOLIO_NAME)', 'Ange SOHONE');
    $container->parameters()->set('env(PORTFOLIO_EMAIL)', 'me@gnango.com');
    $container->parameters()->set('env(PORTFOLIO_CALENDLY_URL)', '');
    $container->parameters()->set('env(PORTFOLIO_CONTENT_FILE)', '');
    $services->set(PlatformShops::class)->arg('$webAppUrl', '%env(WEB_APP_URL)%')->arg('$ttlDays', '%env(int:INVITATION_TTL_DAYS)%');
    $services->set(Portfolio::class)->arg('$secret', '%env(PORTFOLIO_LINK_SECRET)%')->arg('$webAppUrl', '%env(WEB_APP_URL)%');
    $services->set(PortfolioController::class)->arg('$name', '%env(PORTFOLIO_NAME)%')->arg('$email', '%env(PORTFOLIO_EMAIL)%')->arg('$calendlyUrl', '%env(PORTFOLIO_CALENDLY_URL)%')->arg('$contentFile', '%env(PORTFOLIO_CONTENT_FILE)%');
    $services->set(PayoutAccounts::class)->arg('$webAppUrl', '%env(WEB_APP_URL)%');
    if ($test) {
        // tests drive these from memory
        $services->set(FakeConnect::class)->public();
        $services->alias(StripeOnboarding::class, FakeConnect::class);
        $services->alias(PayPalOnboarding::class, FakeConnect::class);
        $services->set(RecordingMailer::class)->public();
        $services->alias(Mailer::class, RecordingMailer::class);
        $services->set(FakeProvisioner::class)->public();
        $services->alias(AccountProvisioner::class, FakeProvisioner::class);

        return;
    }
    $services->set(HttpClientInterface::class)->factory([HttpClient::class, 'create']);
    $services->set(StripeConnect::class)->arg('$fallbackKey', '%env(STRIPE_SECRET_KEY)%')->arg('$apiUrl', '%env(STRIPE_API_URL)%');
    $services->alias(StripeOnboarding::class, StripeConnect::class);
    $services->set(PayPalConnect::class)->arg('$clientId', '%env(PAYPAL_CLIENT_ID)%')->arg('$clientSecret', '%env(PAYPAL_CLIENT_SECRET)%')
        ->arg('$partnerId', '%env(PAYPAL_PARTNER_ID)%')->arg('$apiUrl', '%env(PAYPAL_API_URL)%');
    $services->alias(PayPalOnboarding::class, PayPalConnect::class);
    $services->set(Mailer::class)->factory([MailerFactory::class, 'create'])
        ->args(['%env(SMTP_HOST)%', '%env(int:SMTP_PORT)%', '%env(SMTP_USERNAME)%', '%env(SMTP_PASSWORD)%', '%env(SMTP_SENDER)%', '%env(SMTP_SECURITY)%', service('logger')->nullOnInvalid()]);
    $services->set(AccountProvisioner::class)->factory([ProvisionerFactory::class, 'create'])
        ->args([service(HttpClientInterface::class), '%env(KEYCLOAK_URL)%', '%env(KEYCLOAK_REALM)%', '%env(KEYCLOAK_ADMIN_CLIENT_ID)%', '%env(KEYCLOAK_ADMIN_CLIENT_SECRET)%']);
};
