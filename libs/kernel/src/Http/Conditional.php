<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** JSON with an ETag: a client that already has this version gets 304 and no body. */
final class Conditional
{
    public const REVALIDATE = 'private, no-cache';
    public const NO_STORE = 'no-store';
    public const SHORT_PRIVATE = 'private, max-age=5';

    /** @param array<string, string> $headers */
    public static function json(Request $request, mixed $body, string $etag, string $cacheControl = self::REVALIDATE, int $status = 200, array $headers = []): Response
    {
        $headers += ['ETag' => $etag, 'Cache-Control' => $cacheControl];
        if ($status === 200 && self::matches($request, $etag)) {
            return new Response('', 304, $headers);
        }

        return new JsonResponse($body, $status, $headers);
    }

    public static function strong(int $version): string
    {
        return '"'.$version.'"';
    }

    /** @param list<string|int|null> $parts */
    public static function weak(array $parts): string
    {
        return 'W/"'.substr(hash('sha256', implode('|', array_map(static fn (string|int|null $p): string => (string) $p, $parts))), 0, 32).'"';
    }

    public static function matches(Request $request, string $etag): bool
    {
        $given = (string) $request->headers->get('If-None-Match', '');
        if ($given === '') {
            return false;
        }
        $bare = static fn (string $e): string => ltrim(trim($e), 'W/');

        foreach (explode(',', $given) as $candidate) {
            if (trim($candidate) === '*' || $bare($candidate) === $bare($etag)) {
                return true;
            }
        }

        return false;
    }
}
