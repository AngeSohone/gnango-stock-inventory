<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Gnango\Kernel\Error\PreconditionRequired;
use Symfony\Component\HttpFoundation\Request;

/** Optimistic concurrency over HTTP: the version read comes back in `If-Match`, the current one goes out in `ETag`. */
final class IfMatch
{
    public static function version(Request $request): int
    {
        $header = trim((string) $request->headers->get('If-Match', ''), " \t\"");
        if ($header === '' || preg_match('/^\d{1,9}$/', $header) !== 1) {
            throw new PreconditionRequired('send the version you read in the If-Match header');
        }

        return (int) $header;
    }

    public static function etag(int $version): string
    {
        return '"'.$version.'"';
    }
}
