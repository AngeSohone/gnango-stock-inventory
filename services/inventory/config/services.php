<?php

declare(strict_types=1);

use Gnango\Inventory\Application\StockRepository;
use Gnango\Inventory\Application\VariantRefRepository;
use Gnango\Inventory\Infrastructure\DbalStockRepository;
use Gnango\Inventory\Infrastructure\DbalVariantRefRepository;
use Gnango\Inventory\Infrastructure\InMemoryStockRepository;
use Gnango\Inventory\Infrastructure\InMemoryVariantRefRepository;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Inventory\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory; every other environment uses PostgreSQL (DATABASE_URL)
    $test = $container->env() === 'test';
    $services->alias(StockRepository::class, $test ? InMemoryStockRepository::class : DbalStockRepository::class);
    $services->alias(VariantRefRepository::class, $test ? InMemoryVariantRefRepository::class : DbalVariantRefRepository::class)->public();
};
