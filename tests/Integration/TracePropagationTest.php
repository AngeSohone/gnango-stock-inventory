<?php

declare(strict_types=1);

namespace Gnango\Tests\Integration;

use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Messaging\BrokerConsumer;
use Gnango\Kernel\Messaging\BrokerPublisher;
use Gnango\Kernel\Messaging\OutboxRelay;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Telemetry\Telemetry;
use Gnango\Kernel\Tests\TestDatabases;
use OpenTelemetry\API\Logs\NoopLoggerProvider;
use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** One trace from the request that wrote an event to the outbox, through the broker, to the consumer and its SQL. */
#[Group('integration')]
final class TracePropagationTest extends TestCase
{
    private InMemoryExporter $spans;

    public static function setUpBeforeClass(): void
    {
        if (TestDatabases::url() === null) {
            self::markTestSkipped('TEST_DATABASE_URL is not set');
        }
    }

    public static function tearDownAfterClass(): void
    {
        TestDatabases::dropAll();
    }

    protected function setUp(): void
    {
        $this->spans = new InMemoryExporter();
        Telemetry::install(new TracerProvider([new SimpleSpanProcessor($this->spans)]), new NoopMeterProvider(), new NoopLoggerProvider());
    }

    protected function tearDown(): void
    {
        Telemetry::reset();
    }

    public function testTheConsumerAndItsSqlJoinTheProducersTrace(): void
    {
        $service = ConnectionFactory::create(TestDatabases::create('trace_catalog', dirname(__DIR__, 2).'/services/catalog/migrations'));
        $events = ConnectionFactory::create(TestDatabases::create('trace_events'));
        $consumerDb = ConnectionFactory::create(TestDatabases::create('trace_consumer'));
        $seen = [];
        $consumer = new BrokerConsumer($events, 'tester', ['catalog.thing.happened.v1' => static function (array $envelope) use (&$seen, $consumerDb): void {
            $seen[] = Telemetry::traceId();
            $consumerDb->fetchOne('SELECT 1');
        }], retryDelay: 0.0);
        $consumer->start();

        // the request: its span is active while the event is written to the outbox
        $request = Telemetry::tracer()->spanBuilder('POST /api/v1/things')->setSpanKind(SpanKind::KIND_SERVER)->startSpan();
        $scope = $request->activate();
        $event = new class implements DomainEvent {
            public function type(): string
            {
                return 'catalog.thing.happened.v1';
            }

            public function subject(): string
            {
                return 'thing-1';
            }

            public function shopId(): ?string
            {
                return null;
            }

            public function data(): array
            {
                return ['n' => 1];
            }
        };
        (new OutboxEventBus($service, new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00')), 'catalog'))->publish([$event]);
        $scope->detach();
        $request->end();
        $traceId = $request->getContext()->getTraceId();

        // later, in the worker, outside any request
        self::assertSame(1, (new OutboxRelay($service, new BrokerPublisher($events)))->runOnce());
        self::assertSame(1, $consumer->runOnce());

        self::assertSame([$traceId], $seen, 'the handler runs inside the producer\'s trace');
        /** @var list<ImmutableSpan> $spans */
        $spans = array_values($this->spans->getSpans());
        $byName = [];
        foreach ($spans as $span) {
            $byName[$span->getName()][] = $span;
        }
        $publish = $byName['catalog.thing.happened.v1 publish'][0] ?? null;
        $process = $byName['catalog.thing.happened.v1 process'][0] ?? null;
        self::assertNotNull($publish);
        self::assertNotNull($process);
        self::assertSame([SpanKind::KIND_PRODUCER, $traceId], [$publish->getKind(), $publish->getTraceId()]);
        self::assertSame([SpanKind::KIND_CONSUMER, $traceId], [$process->getKind(), $process->getTraceId()]);
        self::assertSame('tester', $process->getAttributes()->get('messaging.destination.name'));

        // SQL: the outbox insert under the request, the consumer's query under the consumer span; none for the polling
        $sql = array_values(array_filter($spans, static fn (ImmutableSpan $s): bool => $s->getKind() === SpanKind::KIND_CLIENT));
        $insert = array_values(array_filter($sql, static fn (ImmutableSpan $s): bool => str_starts_with((string) $s->getAttributes()->get('db.query.text'), 'INSERT INTO outbox')));
        self::assertCount(1, $insert);
        self::assertSame([$traceId, $request->getContext()->getSpanId(), 'INSERT', 'postgresql'], [
            $insert[0]->getTraceId(), $insert[0]->getParentSpanId(), $insert[0]->getAttributes()->get('db.operation.name'), $insert[0]->getAttributes()->get('db.system.name'),
        ]);
        $select = array_values(array_filter($sql, static fn (ImmutableSpan $s): bool => $s->getAttributes()->get('db.query.text') === 'SELECT 1'));
        self::assertCount(1, $select);
        self::assertSame($process->getSpanId(), $select[0]->getParentSpanId());
        foreach ($sql as $span) {
            self::assertSame($traceId, $span->getTraceId(), 'no SQL outside the trace: '.$span->getName());
        }
        $service->close();
        $events->close();
        $consumerDb->close();
    }
}
