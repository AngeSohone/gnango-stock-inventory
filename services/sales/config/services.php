<?php

declare(strict_types=1);

use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Application\VariantRefRepository;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalVariantRefRepository;
use Gnango\Sales\Infrastructure\InMemoryOrderRepository;
use Gnango\Sales\Infrastructure\InMemoryVariantRefRepository;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Sales\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory; every other environment uses PostgreSQL (DATABASE_URL)
    $test = $container->env() === 'test';
    $services->alias(OrderRepository::class, $test ? InMemoryOrderRepository::class : DbalOrderRepository::class);
    $services->alias(VariantRefRepository::class, $test ? InMemoryVariantRefRepository::class : DbalVariantRefRepository::class)->public();
};
