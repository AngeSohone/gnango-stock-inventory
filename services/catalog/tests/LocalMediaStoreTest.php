<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests;

use Gnango\Catalog\Infrastructure\LocalMediaStore;
use PHPUnit\Framework\TestCase;

final class LocalMediaStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/media_'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/products/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->dir.'/products/*') ?: [] as $folder) {
            rmdir($folder);
        }
        @rmdir($this->dir.'/products');
        @rmdir($this->dir);
    }

    public function testAFileIsWrittenAtomicallyAndServedByItsPublicUrl(): void
    {
        $store = new LocalMediaStore($this->dir, 'https://cdn.example/media/');
        $key = 'products/0192e3a0-0000-7000-8000-0000000000a1/0192e3a0-0000-7000-8000-0000000000b1.jpg';
        self::assertSame("https://cdn.example/media/{$key}", $store->put($key, 'bytes', 'image/jpeg'));
        self::assertSame('bytes', $store->read($key));
        self::assertSame("{$this->dir}/{$key}", $store->path($key));
        self::assertSame([], glob($this->dir.'/products/*/*.part'));
    }

    public function testKeysThatAreNotOursAreRefused(): void
    {
        $store = new LocalMediaStore($this->dir, 'https://cdn.example/media');
        self::assertNull($store->path('../../etc/passwd'));
        self::assertNull($store->read('products/x/y.jpg'));
        $this->expectException(\InvalidArgumentException::class);
        $store->put('../escape.jpg', 'x', 'image/jpeg');
    }
}
