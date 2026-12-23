<?php

declare(strict_types=1);

use Gnango\Kernel\Clock\Clock;
use Gnango\Marketing\Application\CampaignRepository;
use Gnango\Marketing\Application\PageClient;
use Gnango\Marketing\Application\ProductRepository;
use Gnango\Marketing\Application\PublishDuePosts;
use Gnango\Marketing\Application\Publishers;
use Gnango\Marketing\Application\RenewMetaTokens;
use Gnango\Marketing\Application\RenewTikTokTokens;
use Gnango\Marketing\Application\Sealer;
use Gnango\Marketing\Application\SecretBox;
use Gnango\Marketing\Application\Settings;
use Gnango\Marketing\Application\ShopRepository;
use Gnango\Marketing\Application\Signer;
use Gnango\Marketing\Application\SocialLogins;
use Gnango\Marketing\Application\SocialPostRepository;
use Gnango\Marketing\Infrastructure\SandboxPageClient;
use Gnango\Marketing\Infrastructure\SandboxPublisher;
use Gnango\Marketing\Infrastructure\Wiring;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Marketing\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory with simulated networks; every other environment uses PostgreSQL (DATABASE_URL)
    $env = $container->env();
    $test = $env === 'test';
    $pick = static fn (string $name): string => 'Gnango\\Marketing\\Infrastructure\\'.($test ? 'InMemory' : 'Dbal').$name;
    $services->alias(ShopRepository::class, $pick('ShopRepository'))->public();
    $services->alias(ProductRepository::class, $pick('ProductRepository'))->public();
    $services->alias(CampaignRepository::class, $pick('CampaignRepository'))->public();
    $services->alias(SocialPostRepository::class, $pick('SocialPostRepository'))->public();

    // networks: the sandbox is the default in development and tests (nothing leaves Gnango) and refused in production
    $container->parameters()->set('env(SOCIAL_SANDBOX)', $env === 'prod' ? 'false' : 'true');
    $container->parameters()->set('env(SOCIAL_ENCRYPTION_KEYS)', '');
    $container->parameters()->set('env(SOCIAL_STATE_KEY)', '');
    $container->parameters()->set('env(STOREFRONT_URL)', 'http://localhost:5173');
    $container->parameters()->set('env(WEB_APP_URL)', 'http://localhost:5173');
    $container->parameters()->set('env(META_GRAPH_VERSION)', 'v21.0');
    foreach (['META_APP_ID', 'META_APP_SECRET', 'META_BUSINESS_ID', 'TIKTOK_APP_KEY', 'TIKTOK_APP_SECRET', 'TIKTOK_SERVICE_ID'] as $name) {
        $container->parameters()->set("env({$name})", '');
    }
    foreach (['TIKTOK_DEFAULT_WEIGHT_GRAMS' => '500', 'TIKTOK_DEFAULT_LENGTH_CM' => '20', 'TIKTOK_DEFAULT_WIDTH_CM' => '15', 'TIKTOK_DEFAULT_HEIGHT_CM' => '10'] as $name => $default) {
        $container->parameters()->set("env({$name})", $default);
    }
    $services->set(HttpClientInterface::class)->factory([HttpClient::class, 'create']);
    $services->set(Settings::class)->args([
        '%env(STOREFRONT_URL)%', '%env(WEB_APP_URL)%', '%env(META_GRAPH_VERSION)%', '%env(META_APP_ID)%', '%env(META_APP_SECRET)%', '%env(META_BUSINESS_ID)%',
        '%env(TIKTOK_APP_KEY)%', '%env(TIKTOK_APP_SECRET)%', '%env(TIKTOK_SERVICE_ID)%',
        '%env(int:TIKTOK_DEFAULT_WEIGHT_GRAMS)%', '%env(int:TIKTOK_DEFAULT_LENGTH_CM)%', '%env(int:TIKTOK_DEFAULT_WIDTH_CM)%', '%env(int:TIKTOK_DEFAULT_HEIGHT_CM)%',
    ])->public();
    $services->set(SecretBox::class)->factory([Wiring::class, 'secretBox'])->args(['%env(SOCIAL_ENCRYPTION_KEYS)%', $env])->public();
    $services->set(Signer::class)->factory([Wiring::class, 'signer'])->args(['%env(SOCIAL_STATE_KEY)%', $env, service(Clock::class)])->public();
    $services->set(Sealer::class)->factory([Wiring::class, 'sealer'])->args(['%env(SOCIAL_STATE_KEY)%', $env, service(Clock::class)])->public();
    $services->set(SandboxPublisher::class)->public();
    $services->set(SandboxPageClient::class)->public();
    $services->set(Publishers::class)->factory([Wiring::class, 'publishers'])
        ->args(['%env(bool:SOCIAL_SANDBOX)%', $env, service(SecretBox::class), service(HttpClientInterface::class), service(Clock::class), service(Settings::class), service(SandboxPublisher::class)])->public();
    $services->set(SocialLogins::class)->factory([Wiring::class, 'logins'])
        ->args(['%env(bool:SOCIAL_SANDBOX)%', $env, service(HttpClientInterface::class), service(Clock::class), service(Settings::class)])->public();
    $services->set(PageClient::class)->factory([Wiring::class, 'pageClient'])
        ->args(['%env(bool:SOCIAL_SANDBOX)%', $env, service(HttpClientInterface::class), service(Clock::class), service(Settings::class), service(SandboxPageClient::class)])->public();

    if ($test) {
        foreach ([RenewMetaTokens::class, RenewTikTokTokens::class, PublishDuePosts::class] as $job) {
            $services->set($job)->public();
        }
    }
};
