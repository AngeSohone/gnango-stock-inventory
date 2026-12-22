<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

interface VideoEncoder
{
    /** @return string a smaller H.264 MP4, or the original bytes when nothing better can be made */
    public function encode(string $data): string;
}
