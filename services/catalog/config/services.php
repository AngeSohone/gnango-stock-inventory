<?php

declare(strict_types=1);

use Gnango\Catalog\Application\CategoryRepository;
use Gnango\Catalog\Application\Import\SpreadsheetReader;
use Gnango\Catalog\Application\MediaStore;
use Gnango\Catalog\Application\PhotoNormalizer;
use Gnango\Catalog\Application\ProductRepository;
use Gnango\Catalog\Application\ProviderRepository;
use Gnango\Catalog\Application\ShopSettingsRepository;
use Gnango\Catalog\Application\VideoEncoder;
use Gnango\Catalog\Infrastructure\DbalCategoryRepository;
use Gnango\Catalog\Infrastructure\DbalProductRepository;
use Gnango\Catalog\Infrastructure\DbalProviderRepository;
use Gnango\Catalog\Infrastructure\DbalShopSettingsRepository;
use Gnango\Catalog\Infrastructure\FfmpegVideoEncoder;
use Gnango\Catalog\Infrastructure\GdPhotoNormalizer;
use Gnango\Catalog\Infrastructure\InMemoryCategoryRepository;
use Gnango\Catalog\Infrastructure\InMemoryMediaStore;
use Gnango\Catalog\Infrastructure\InMemoryProductRepository;
use Gnango\Catalog\Infrastructure\InMemoryProviderRepository;
use Gnango\Catalog\Infrastructure\InMemoryShopSettingsRepository;
use Gnango\Catalog\Infrastructure\LocalMediaStore;
use Gnango\Catalog\Infrastructure\XlsxReader;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Gnango\\Catalog\\', __DIR__.'/../src/')->exclude([__DIR__.'/../src/Kernel.php', __DIR__.'/../src/Domain/']);
    // tests run in memory; every other environment uses PostgreSQL (DATABASE_URL)
    $services->alias(ProductRepository::class, $container->env() === 'test' ? InMemoryProductRepository::class : DbalProductRepository::class);
    $container->parameters()->set('env(MEDIA_DIR)', '%kernel.project_dir%/var/media');
    $container->parameters()->set('env(MEDIA_PUBLIC_URL)', 'http://localhost:8002/media');
    if ($container->env() === 'test') {
        $services->set(MediaStore::class, InMemoryMediaStore::class)->public();
    } else {
        $services->set(MediaStore::class, LocalMediaStore::class)->args(['%env(MEDIA_DIR)%', '%env(MEDIA_PUBLIC_URL)%']);
    }
    $services->alias(SpreadsheetReader::class, XlsxReader::class);
    $services->alias(PhotoNormalizer::class, GdPhotoNormalizer::class);
    $services->alias(VideoEncoder::class, FfmpegVideoEncoder::class);
    $services->alias(CategoryRepository::class, $container->env() === 'test' ? InMemoryCategoryRepository::class : DbalCategoryRepository::class);
    $services->alias(ProviderRepository::class, $container->env() === 'test' ? InMemoryProviderRepository::class : DbalProviderRepository::class);
    $services->alias(ShopSettingsRepository::class, $container->env() === 'test' ? InMemoryShopSettingsRepository::class : DbalShopSettingsRepository::class)->public();
};
