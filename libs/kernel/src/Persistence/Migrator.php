<?php

declare(strict_types=1);

namespace Gnango\Kernel\Persistence;

use Doctrine\DBAL\Connection;

/**
 * Applies the `NNNN_name.sql` files of a folder in order, each in one transaction, and remembers them in
 * `schema_migrations`. A file never changes after it was applied (its checksum is checked): add a new one.
 */
final readonly class Migrator
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return list<string> the versions applied by this call */
    public function migrate(string $directory): array
    {
        $this->connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS schema_migrations (version varchar(100) PRIMARY KEY, checksum char(64) NOT NULL, applied_at timestamptz NOT NULL DEFAULT now())',
        );
        $files = glob(rtrim($directory, '/').'/*.sql') ?: [];
        sort($files);
        $applied = [];
        foreach ($files as $file) {
            $version = basename($file, '.sql');
            $sql = (string) file_get_contents($file);
            $checksum = hash('sha256', $sql);
            $known = $this->connection->fetchOne('SELECT checksum FROM schema_migrations WHERE version = ?', [$version]);
            if ($known !== false) {
                if ($known !== $checksum) {
                    throw new \RuntimeException("migration {$version} was modified after it was applied: write a new one");
                }
                continue;
            }
            $this->connection->transactional(function (Connection $c) use ($sql, $version, $checksum): void {
                $c->executeStatement($sql);
                $c->executeStatement('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)', [$version, $checksum]);
            });
            $applied[] = $version;
        }

        return $applied;
    }
}
