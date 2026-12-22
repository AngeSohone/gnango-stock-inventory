<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

/** One process per service: relays its outbox, handles the events it subscribed to, runs its periodic jobs. */
final class Worker
{
    /** @param iterable<PeriodicJob> $jobs */
    public function __construct(private readonly OutboxRelay $relay, private readonly BrokerConsumer $consumer, private readonly iterable $jobs = [])
    {
    }

    /** @param callable(): bool $shouldStop */
    public function run(callable $shouldStop, int $idleMilliseconds = 1000): void
    {
        $this->consumer->start();
        $lastPurge = time();
        /** @var array<int|string, int> $lastRun */
        $lastRun = [];
        while (!$shouldStop()) {
            try {
                $work = $this->relay->runOnce() + $this->consumer->runOnce();
                $now = time();
                foreach ($this->jobs as $key => $job) {
                    if ($now - ($lastRun[$key] ?? 0) >= $job->intervalSeconds()) {
                        $lastRun[$key] = $now;
                        $work += $job();
                    }
                }
                if ($now - $lastPurge > 3600) {
                    $lastPurge = $now;
                    $this->consumer->purge();
                }
            } catch (\Throwable $e) {
                fwrite(\STDERR, 'worker: '.$e->getMessage()."\n"); // database unreachable: try again shortly
                $work = 0;
                sleep(2);
            }
            if ($work === 0) {
                $this->consumer->wait($idleMilliseconds);
            }
        }
    }
}
