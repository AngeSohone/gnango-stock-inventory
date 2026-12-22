<?php

declare(strict_types=1);

use Gnango\Account\Application\ShopRepository;
use Gnango\Account\Infrastructure\DbalShopRepository;
use Gnango\Account\Infrastructure\InMemoryShopRepository;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Account\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory; every other environment uses PostgreSQL (DATABASE_URL)
    $services->alias(ShopRepository::class, $container->env() === 'test' ? InMemoryShopRepository::class : DbalShopRepository::class);
};
