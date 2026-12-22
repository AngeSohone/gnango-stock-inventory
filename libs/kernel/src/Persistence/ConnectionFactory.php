<?php

declare(strict_types=1);

namespace Gnango\Kernel\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

final class ConnectionFactory
{
    /** `postgresql://user:password@host:5432/dbname` (what `DATABASE_URL` holds); connects on first use. */
    public static function create(string $url): Connection
    {
        if ($url === '') {
            throw new \RuntimeException('DATABASE_URL is not set');
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'], $parts['path'])) {
            throw new \RuntimeException('DATABASE_URL is not a valid URL');
        }

        $params = [
            'driver' => 'pdo_pgsql',
            'host' => $parts['host'],
            'port' => $parts['port'] ?? 5432,
            'dbname' => ltrim($parts['path'], '/'),
        ];
        if (isset($parts['user'])) {
            $params['user'] = rawurldecode($parts['user']);
        }
        if (isset($parts['pass'])) {
            $params['password'] = rawurldecode($parts['pass']);
        }

        return DriverManager::getConnection($params);
    }
}
