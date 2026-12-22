<?php

declare(strict_types=1);

namespace Gnango\Kernel\Tests;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\Migrator;

/** Throw-away databases on the server of TEST_DATABASE_URL (a non-superuser role that may create databases). */
final class TestDatabases
{
    /** @var list<string> */
    private static array $created = [];
    private static ?Connection $admin = null;

    public static function url(): ?string
    {
        $url = getenv('TEST_DATABASE_URL');

        return $url === false || $url === '' ? null : $url;
    }

    /** A fresh database (optionally migrated); returns its URL. */
    public static function create(string $prefix, ?string $migrations = null): string
    {
        $url = self::url() ?? throw new \LogicException('TEST_DATABASE_URL is not set');
        self::$admin ??= ConnectionFactory::create($url);
        $name = $prefix.'_'.bin2hex(random_bytes(4));
        self::$admin->executeStatement('CREATE DATABASE '.$name);
        self::$created[] = $name;
        $own = self::urlFor($url, $name);
        if ($migrations !== null) {
            $connection = ConnectionFactory::create($own);
            (new Migrator($connection))->migrate($migrations);
            $connection->close();
        }

        return $own;
    }

    public static function dropAll(): void
    {
        foreach (self::$created as $name) {
            self::$admin?->executeStatement('DROP DATABASE IF EXISTS '.$name.' WITH (FORCE)');
        }
        self::$created = [];
        self::$admin?->close();
        self::$admin = null;
    }

    private static function urlFor(string $url, string $database): string
    {
        $parts = parse_url($url);

        return sprintf(
            'postgresql://%s:%s@%s:%d/%s',
            rawurlencode((string) ($parts['user'] ?? '')),
            rawurlencode((string) ($parts['pass'] ?? '')),
            $parts['host'] ?? 'localhost',
            $parts['port'] ?? 5432,
            $database,
        );
    }
}
