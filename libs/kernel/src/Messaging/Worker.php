<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

use Gnango\Kernel\Telemetry\Telemetry;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * One process per service: relays its outbox, handles the events it subscribed to, runs its periodic jobs. Each job
 * run is a span (`job ExpireOrdersJob`); what telemetry buffered is sent after work and at least every few seconds.
 */
final class Worker
{
    private const FLUSH_SECONDS = 5;

    /** @param iterable<PeriodicJob> $jobs */
    public function __construct(
        private readonly OutboxRelay $relay,
        private readonly BrokerConsumer $consumer,
        private readonly iterable $jobs = [],
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** @param callable(): bool $shouldStop */
    public function run(callable $shouldStop, int $idleMilliseconds = 1000): void
    {
        $this->consumer->start();
        $lastPurge = time();
        $lastFlush = time();
        /** @var array<int|string, int> $lastRun */
        $lastRun = [];
        while (!$shouldStop()) {
            try {
                $work = $this->relay->runOnce() + $this->consumer->runOnce();
                $now = time();
                foreach ($this->jobs as $key => $job) {
                    if ($now - ($lastRun[$key] ?? 0) >= $job->intervalSeconds()) {
                        $lastRun[$key] = $now;
                        $work += $this->runJob($job);
                    }
                }
                if ($now - $lastPurge > 3600) {
                    $lastPurge = $now;
                    $this->consumer->purge();
                }
            } catch (\Throwable $e) {
                $this->logger->error('worker: {error}', ['error' => $e->getMessage(), 'exception' => $e]); // database unreachable: try again shortly
                $work = 0;
                sleep(2);
            }
            if ($work > 0 || time() - $lastFlush >= self::FLUSH_SECONDS) {
                Telemetry::flush();
                $lastFlush = time();
            }
            if ($work === 0) {
                $this->consumer->wait($idleMilliseconds);
            }
        }
        Telemetry::flush();
    }

    /** A failing job is logged and retried at its next turn; the other jobs and the events go on. */
    private function runJob(PeriodicJob $job): int
    {
        $name = (new \ReflectionClass($job))->getShortName();
        $span = Telemetry::tracer('gnango.jobs')->spanBuilder('job '.$name)
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttribute('gnango.job', $job::class)
            ->startSpan();
        $scope = $span->activate();
        try {
            $done = $job();
            $span->setAttribute('gnango.job.items', $done);

            return $done;
        } catch (\Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());
            $this->logger->error('periodic job {job} failed: {error}', ['job' => $name, 'error' => $e->getMessage(), 'exception' => $e]);

            return 0;
        } finally {
            $scope->detach();
            $span->end();
        }
    }
}
