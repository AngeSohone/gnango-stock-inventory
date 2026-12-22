<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

interface PhotoNormalizer
{
    /** @return string a JPEG of at most 1600 px, without metadata */
    public function normalize(string $data): string;
}
