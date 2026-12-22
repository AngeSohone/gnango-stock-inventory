<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;

/**
 * The shop's subdomain (`<slug>.example.com`): a DNS label of 3 to 40 lowercase letters, digits and single hyphens, never at
 * either end. The platform's own host names are reserved.
 */
final class Slug
{
    public const MIN = 3;
    public const MAX = 40;

    private const RESERVED = ['www', 'app', 'api', 'auth', 'admin', 'mail', 'email', 'smtp', 'imap', 'pop', 'ftp', 'ns1', 'ns2', 'mx', 'webmail', 'static', 'assets', 'cdn', 'media', 'status', 'help', 'support', 'docs', 'blog', 'shop', 'shops', 'store', 'staging', 'dev', 'test', 'demo', 'login', 'logout', 'signup', 'register', 'account', 'accounts', 'dashboard', 'gnango', 'root', 'localhost', 'autoconfig', 'autodiscover', '_dmarc'];

    private const FOLD = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss',
    ];

    /** A candidate from a shop name: accents folded, everything but letters and digits becomes `-`. */
    public static function slugify(string $name): string
    {
        $folded = strtr(mb_strtolower($name), self::FOLD);
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', $folded), '-');
        $base = trim(substr($base, 0, self::MAX), '-');

        return strlen($base) >= self::MIN ? $base : trim(substr(trim($base.'-boutique', '-'), 0, self::MAX), '-');
    }

    /** The slug cleaned (trimmed, lowercased), or an error. */
    public static function check(string $value): string
    {
        $slug = strtolower(trim($value));
        if (strlen($slug) < self::MIN || strlen($slug) > self::MAX || preg_match('/^[a-z0-9](?:[a-z0-9]|-(?!-))*[a-z0-9]$/', $slug) !== 1) {
            throw new InvalidValue('the address has 3 to 40 letters, digits or single hyphens, and does not start or end with a hyphen', 'slug');
        }
        if (in_array($slug, self::RESERVED, true)) {
            throw new InvalidValue('this address is reserved', 'slug');
        }

        return $slug;
    }

    /** `awa-wax`, then `awa-wax-2`, `awa-wax-3`…: the first candidate that is valid and that `$taken` does not refuse. */
    public static function firstFree(string $name, callable $taken): string
    {
        $base = self::slugify($name);
        for ($n = 1; $n < 200; ++$n) {
            $suffix = $n === 1 ? '' : "-{$n}";
            $candidate = rtrim(substr($base, 0, self::MAX - strlen($suffix)), '-').$suffix;
            try {
                self::check($candidate);
            } catch (InvalidValue) {
                continue; // reserved or too short: the next number may do
            }
            if (!$taken($candidate)) {
                return $candidate;
            }
        }

        throw new InvalidValue('no free address could be derived from this name: choose one', 'slug');
    }
}
