<?php

declare(strict_types=1);

use Gnango\Sales\Application\CustomerRepository;
use Gnango\Sales\Application\ExpenseRepository;
use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Application\ProfileRepository;
use Gnango\Sales\Application\ReviewRepository;
use Gnango\Sales\Application\SequenceRepository;
use Gnango\Sales\Application\VariantRefRepository;
use Gnango\Sales\Infrastructure\DbalCustomerRepository;
use Gnango\Sales\Infrastructure\DbalExpenseRepository;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalProfileRepository;
use Gnango\Sales\Infrastructure\DbalReviewRepository;
use Gnango\Sales\Infrastructure\DbalSequenceRepository;
use Gnango\Sales\Infrastructure\DbalVariantRefRepository;
use Gnango\Sales\Infrastructure\InMemoryCustomerRepository;
use Gnango\Sales\Infrastructure\InMemoryExpenseRepository;
use Gnango\Sales\Infrastructure\InMemoryOrderRepository;
use Gnango\Sales\Infrastructure\InMemoryProfileRepository;
use Gnango\Sales\Infrastructure\InMemoryReviewRepository;
use Gnango\Sales\Infrastructure\InMemorySequenceRepository;
use Gnango\Sales\Infrastructure\InMemoryVariantRefRepository;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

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
};
