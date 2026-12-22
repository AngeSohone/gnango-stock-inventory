<?php

declare(strict_types=1);

use Gnango\Catalog\Application\CategoryRepository;
use Gnango\Catalog\Application\ProductRepository;
use Gnango\Catalog\Application\ProviderRepository;
use Gnango\Catalog\Application\ShopSettingsRepository;
use Gnango\Catalog\Infrastructure\DbalCategoryRepository;
use Gnango\Catalog\Infrastructure\DbalProductRepository;
use Gnango\Catalog\Infrastructure\DbalProviderRepository;
use Gnango\Catalog\Infrastructure\DbalShopSettingsRepository;
use Gnango\Catalog\Infrastructure\InMemoryCategoryRepository;
use Gnango\Catalog\Infrastructure\InMemoryProductRepository;
use Gnango\Catalog\Infrastructure\InMemoryProviderRepository;
use Gnango\Catalog\Infrastructure\InMemoryShopSettingsRepository;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Catalog\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory; every other environment uses PostgreSQL (DATABASE_URL)
    $services->alias(ProductRepository::class, $container->env() === 'test' ? InMemoryProductRepository::class : DbalProductRepository::class);
    $services->alias(CategoryRepository::class, $container->env() === 'test' ? InMemoryCategoryRepository::class : DbalCategoryRepository::class);
    $services->alias(ProviderRepository::class, $container->env() === 'test' ? InMemoryProviderRepository::class : DbalProviderRepository::class);
    $services->alias(ShopSettingsRepository::class, $container->env() === 'test' ? InMemoryShopSettingsRepository::class : DbalShopSettingsRepository::class)->public();
};
