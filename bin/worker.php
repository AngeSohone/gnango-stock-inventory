<?php

declare(strict_types=1);

// Usage: php bin/worker.php <service>
// Needs DATABASE_URL (the service's database) and EVENTS_DATABASE_URL (the shared broker database).
use Doctrine\DBAL\Connection;
use Gnango\Kernel\Messaging\BrokerConsumer;
use Gnango\Kernel\Messaging\BrokerPublisher;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Messaging\OutboxRelay;
use Gnango\Kernel\Messaging\PeriodicJobs;
use Gnango\Kernel\Messaging\Worker;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Psr\Log\LoggerInterface;

require dirname(__DIR__).'/vendor/autoload.php';

$service = $argv[1] ?? '';
$class = 'Gnango\\'.ucfirst($service).'\\Kernel';
if (!preg_match('/^[a-z]+$/', $service) || !class_exists($class)) {
    fwrite(STDERR, "usage: php bin/worker.php <service>\n");
    exit(2);
}
$kernel = new $class(getenv('APP_ENV') ?: 'prod', false);
$kernel->boot();
$container = $kernel->getContainer();
$service_db = $container->get(Connection::class);
$events = ConnectionFactory::create((string) getenv('EVENTS_DATABASE_URL'));
$logger = $container->get(LoggerInterface::class); // stderr + OpenTelemetry (Loki), with trace ids
$log = static function (string $line, bool $error = false) use ($logger): void {
    $error ? $logger->warning($line) : $logger->info($line);
};
$registry = $container->get(HandlerRegistry::class);
$worker = new Worker(
    new OutboxRelay($service_db, new BrokerPublisher($events)),
    new BrokerConsumer($events, $service, $registry->callables(), log: $log),
    $container->get(PeriodicJobs::class)->all(),
    $logger,
);

$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $signal) {
        pcntl_signal($signal, static function () use (&$stop): void { $stop = true; });
    }
}
$log("{$service} worker started");
$worker->run(static fn (): bool => $stop);
$log("{$service} worker stopped");
