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

    /** @param array<string, mixed> $data */
    public static function optionalString(array $data, string $key, int $max = 200): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_string($data[$key])) {
            throw new InvalidValue("{$key} must be text", $key);
        }
        if (mb_strlen($data[$key]) > $max) {
            throw new InvalidValue("{$key} is limited to {$max} characters", $key);
        }

        return trim($data[$key]);
    }

    /** @param array<string, mixed> $data */
    public static function optionalInt(array $data, string $key): ?int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_int($data[$key])) {
            throw new InvalidValue("{$key} must be a whole number", $key);
        }

        return $data[$key];
    }

    /** @param array<string, mixed> $data */
    public static function flag(array $data, string $key): bool
    {
        $value = $data[$key] ?? false;
        if (!is_bool($value)) {
            throw new InvalidValue("{$key} must be true or false", $key);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>|null
     */
    public static function optionalStrings(array $data, string $key): ?array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        $list = $data[$key];
        if (!is_array($list) || !array_is_list($list)) {
            throw new InvalidValue("{$key} must be a list of text", $key);
        }
        foreach ($list as $item) {
            if (!is_string($item)) {
                throw new InvalidValue("{$key} must be a list of text", $key);
            }
        }

        return $list;
    }
}
