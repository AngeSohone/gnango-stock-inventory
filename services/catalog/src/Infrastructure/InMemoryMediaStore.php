<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\MediaStore;

final class InMemoryMediaStore implements MediaStore
{
    /** @var array<string, string> */
    public array $files = [];

    public function put(string $key, string $data, string $contentType): string
    {
        $this->files[$key] = $data;

        return "http://media.test/{$key}";
    }

    public function path(string $key): ?string
    {
        return null;
    }

    public function read(string $key): ?string
    {
        return $this->files[$key] ?? null;
    }
}
