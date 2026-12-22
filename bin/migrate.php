<?php

declare(strict_types=1);

// Usage: php bin/migrate.php <service>     (DATABASE_URL in the environment)
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\Migrator;

require dirname(__DIR__).'/vendor/autoload.php';

$service = $argv[1] ?? '';
$dir = dirname(__DIR__)."/services/{$service}/migrations";
if (!preg_match('/^[a-z]+$/', $service) || !is_dir($dir)) {
    fwrite(STDERR, "usage: php bin/migrate.php <service>   (a service with a migrations folder)\n");
    exit(2);
}
$applied = (new Migrator(ConnectionFactory::create((string) getenv('DATABASE_URL'))))->migrate($dir);
echo $applied === [] ? "{$service}: up to date\n" : "{$service}: applied ".implode(', ', $applied)."\n";
