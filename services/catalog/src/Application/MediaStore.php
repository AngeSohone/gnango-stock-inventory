<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

/** Where uploaded photos and videos live. The key is `products/{shop}/{id}.jpg|mp4`; the URL it returns is public. */
interface MediaStore
{
    public function put(string $key, string $data, string $contentType): string;

    /** The file on disk, when the store has one (it is then served with Range support: Safari will not play a video without it). */
    public function path(string $key): ?string;

    public function read(string $key): ?string;
}
