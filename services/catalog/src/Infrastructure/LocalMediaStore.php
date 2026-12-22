<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\MediaStore;

/** Files on a volume, served by the catalog at `GET /media/{key}` (production can put S3 or a CDN behind the same URLs). */
final readonly class LocalMediaStore implements MediaStore
{
    public const KEY = '#^products/[0-9a-f-]{36}/[0-9a-f-]{36}\.(jpg|mp4)$#';

    private string $root;
    private string $publicUrl;

    public function __construct(string $mediaDir, string $mediaPublicUrl)
    {
        $this->root = rtrim($mediaDir, '/');
        $this->publicUrl = rtrim($mediaPublicUrl, '/');
    }

    public function put(string $key, string $data, string $contentType): string
    {
        if (preg_match(self::KEY, $key) !== 1) {
            throw new \InvalidArgumentException('unexpected media key');
        }
        $path = "{$this->root}/{$key}";
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
            throw new \RuntimeException('cannot create the media directory');
        }
        $tmp = $path.'.part';
        file_put_contents($tmp, $data);
        rename($tmp, $path);

        return "{$this->publicUrl}/{$key}";
    }

    public function path(string $key): ?string
    {
        if (preg_match(self::KEY, $key) !== 1) {
            return null;
        }
        $path = "{$this->root}/{$key}";

        return is_file($path) ? $path : null;
    }

    public function read(string $key): ?string
    {
        $path = $this->path($key);

        return $path === null ? null : (string) file_get_contents($path);
    }
}
