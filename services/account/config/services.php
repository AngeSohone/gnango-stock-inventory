<?php

declare(strict_types=1);

use Gnango\Account\Application\Billing;
use Gnango\Account\Application\CreateShop;
use Gnango\Account\Application\InvitationRepository;
use Gnango\Account\Application\InviteMember;
use Gnango\Account\Application\PlanCatalogue;
use Gnango\Account\Application\PlanPaymentGateway;
use Gnango\Account\Application\ShopRepository;
use Gnango\Account\Application\SubscriptionPaymentRepository;
use Gnango\Account\Infrastructure\DbalInvitationRepository;
use Gnango\Account\Infrastructure\DbalPlanCatalogue;
use Gnango\Account\Infrastructure\DbalShopRepository;
use Gnango\Account\Infrastructure\DbalSubscriptionPaymentRepository;
use Gnango\Account\Infrastructure\InMemoryInvitationRepository;
use Gnango\Account\Infrastructure\InMemoryPlanCatalogue;
use Gnango\Account\Infrastructure\InMemoryShopRepository;
use Gnango\Account\Infrastructure\InMemorySubscriptionPaymentRepository;
use Gnango\Account\Infrastructure\NoPlanGateway;
use Gnango\Account\Infrastructure\SandboxPlanGateway;
use Gnango\Account\Interfaces\Api\MeController;
use Gnango\Account\Interfaces\Api\ProfileController;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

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
};
