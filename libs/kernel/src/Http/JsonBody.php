<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Gnango\Kernel\Error\InvalidValue;
use Symfony\Component\HttpFoundation\Request;

final class JsonBody
{
    /** @return array<string, mixed> */
    public static function read(Request $request): array
    {
        try {
            $data = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidValue('the body must be valid JSON');
        }
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw new InvalidValue('the body must be a JSON object');
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function string(array $data, string $key, int $max = 200): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidValue("{$key} is required", $key);
        }
        if (mb_strlen(trim($value)) > $max) {
            throw new InvalidValue("{$key} is limited to {$max} characters", $key);
        }

        return trim($value);
    }
}
