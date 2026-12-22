<?php

declare(strict_types=1);

use Gnango\Marketing\Application\PageClient;
use Gnango\Marketing\Application\PostRepository;
use Gnango\Marketing\Application\ProfileRepository;
use Gnango\Marketing\Application\PublishDuePosts;
use Gnango\Marketing\Infrastructure\DbalPostRepository;
use Gnango\Marketing\Infrastructure\DbalProfileRepository;
use Gnango\Marketing\Infrastructure\FakePageClient;
use Gnango\Marketing\Infrastructure\InMemoryPostRepository;
use Gnango\Marketing\Infrastructure\InMemoryProfileRepository;
use Gnango\Marketing\Infrastructure\UnconfiguredPageClient;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Marketing\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory with a fake network; every other environment uses PostgreSQL (DATABASE_URL)
    $test = $container->env() === 'test';
    $services->alias(PostRepository::class, $test ? InMemoryPostRepository::class : DbalPostRepository::class);
    $services->alias(ProfileRepository::class, $test ? InMemoryProfileRepository::class : DbalProfileRepository::class)->public();
    $services->alias(PageClient::class, $test ? FakePageClient::class : UnconfiguredPageClient::class)->public();
    $services->set(PublishDuePosts::class)->public();
};
