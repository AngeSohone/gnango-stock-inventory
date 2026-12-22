<?php

declare(strict_types=1);

use Gnango\Inventory\Application\CountRepository;
use Gnango\Inventory\Application\ExpireReservations;
use Gnango\Inventory\Application\IdempotencyStore;
use Gnango\Inventory\Application\ReservationRepository;
use Gnango\Inventory\Application\ShopSettingsRepository;
use Gnango\Inventory\Application\StockRepository;
use Gnango\Inventory\Application\SupplyRepository;
use Gnango\Inventory\Application\TransferRepository;
use Gnango\Inventory\Application\VariantRefRepository;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Inventory\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    if ($container->env() === 'test') {
        $services->set(ExpireReservations::class)->public();
    }
    // tests run in memory; every other environment uses PostgreSQL (DATABASE_URL)
    $test = $container->env() === 'test';
    $pick = static fn (string $name): string => 'Gnango\\Inventory\\Infrastructure\\'.($test ? 'InMemory' : 'Dbal').$name;
    $services->alias(StockRepository::class, $pick('StockRepository'));
    $services->alias(VariantRefRepository::class, $pick('VariantRefRepository'))->public();
    $services->alias(ShopSettingsRepository::class, $pick('ShopSettingsRepository'))->public();
    $services->alias(SupplyRepository::class, $pick('SupplyRepository'));
    $services->alias(ReservationRepository::class, $pick('ReservationRepository'));
    $services->alias(CountRepository::class, $pick('CountRepository'));
    $services->alias(TransferRepository::class, $pick('TransferRepository'));
    $services->alias(IdempotencyStore::class, $pick('IdempotencyStore'));
};
