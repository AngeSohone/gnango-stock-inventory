<?php

declare(strict_types=1);

namespace Gnango\Tests;

use Gnango\Catalog\Kernel as CatalogKernel;
use Gnango\Kernel\Http\ApiExceptionListener;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Telemetry\Logger;
use Gnango\Kernel\Telemetry\Telemetry;
use Gnango\Kernel\Tests\ApiTestCase;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as LogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Metrics\Data\Histogram;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as MetricExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as SpanExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** Traces, metrics and logs of a service, read back from in-memory exporters. */
final class TelemetryTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const MISSING = '0192e3a0-0000-7000-8000-0000000000d9';

    private SpanExporter $spans;
    private MetricExporter $metrics;
    private LogExporter $logs;
    private MeterProvider $meters;

    protected function createKernel(): ServiceKernel
    {
        return new CatalogKernel('test', true);
    }

    protected function setUp(): void
    {
        $this->spans = new SpanExporter();
        $this->metrics = new MetricExporter();
        $this->logs = new LogExporter();
        $resource = Telemetry::resource('catalog', '1.0.0', 'test');
        $meters = MeterProvider::builder()->setResource($resource)->addReader(new ExportingReader($this->metrics))->build();
        \assert($meters instanceof MeterProvider);
        $this->meters = $meters;
        Telemetry::install(
            new TracerProvider([new SimpleSpanProcessor($this->spans)], null, $resource),
            $meters,
            LoggerProvider::builder()->setResource($resource)->addLogRecordProcessor(new SimpleLogRecordProcessor($this->logs))->build(),
        );
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Telemetry::reset();
    }

    /** @return list<ImmutableSpan> */
    private function spans(): array
    {
        /** @var list<ImmutableSpan> $spans */
        $spans = array_values($this->spans->getSpans());

        return $spans;
    }

    public function testARequestIsAServerSpanNamedAfterItsRouteAndItsTraceIdIsReturned(): void
    {
        [$status, $body] = $this->call('GET', '/api/v1/products/'.self::MISSING, null, $this->as('owner', self::SHOP));

        self::assertSame(404, $status);
        $spans = $this->spans();
        self::assertCount(1, $spans);
        $span = $spans[0];
        self::assertSame(['GET /api/v1/products/{id}', SpanKind::KIND_SERVER], [$span->getName(), $span->getKind()]);
        self::assertSame([404, '/api/v1/products/{id}', self::SHOP], [
            $span->getAttributes()->get('http.response.status_code'), $span->getAttributes()->get('http.route'), $span->getAttributes()->get('gnango.shop_id'),
        ]);
        self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode(), 'a refusal is not an error of the service');
        self::assertSame($span->getTraceId(), $this->responseHeaders['x-trace-id'] ?? null);
        self::assertSame($span->getTraceId(), $body['trace_id'] ?? null, 'the error body quotes the trace');
        self::assertNotSame('', $this->responseHeaders['x-request-id'] ?? '');
    }

    public function testTheCallersTraceIsContinued(): void
    {
        $traceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $parent = '00f067aa0ba902b7';
        $this->call('GET', '/api/v1/products/'.self::MISSING, null, $this->as('owner', self::SHOP) + ['traceparent' => "00-{$traceId}-{$parent}-01", 'X-Request-Id' => 'req-42']);

        $span = $this->spans()[0];
        self::assertSame([$traceId, $parent], [$span->getTraceId(), $span->getParentSpanId()]);
        self::assertSame('req-42', $this->responseHeaders['x-request-id'] ?? null);
    }

    public function testHealthIsNotTraced(): void
    {
        [$status] = $this->call('GET', '/health');
        self::assertSame(200, $status);
        self::assertSame([], $this->spans());
        self::assertArrayNotHasKey('x-trace-id', $this->responseHeaders);
    }

    public function testTheDurationOfEachRequestIsMeasuredByRoute(): void
    {
        $this->call('GET', '/api/v1/products/'.self::MISSING, null, $this->as('owner', self::SHOP));
        $this->meters->forceFlush();

        $found = null;
        foreach ($this->metrics->collect() as $metric) {
            if ($metric->name === 'http.server.request.duration') {
                $found = $metric;
            }
        }
        self::assertNotNull($found);
        self::assertSame('s', $found->unit);
        self::assertInstanceOf(Histogram::class, $found->data);
        $point = [...$found->data->dataPoints][0];
        self::assertSame(1, $point->count);
        self::assertSame(['GET', '/api/v1/products/{id}', 404], [
            $point->attributes->get('http.request.method'), $point->attributes->get('http.route'), $point->attributes->get('http.response.status_code'),
        ]);
    }

    public function testAnUnexpectedErrorIsLoggedAndAnswered500WithTheTraceId(): void
    {
        $stream = fopen('php://memory', 'w+');
        \assert(is_resource($stream));
        $listener = new ApiExceptionListener(new Logger('catalog', LogLevel::INFO, $stream));
        $span = Telemetry::tracer()->spanBuilder('test')->startSpan();
        $scope = $span->activate();
        try {
            $event = new ExceptionEvent($this->kernel, Request::create('/api/v1/boom'), HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('database exploded'));
            $listener($event);
        } finally {
            $scope->detach();
            $span->end();
        }
        $response = $event->getResponse();
        self::assertNotNull($response);
        $body = json_decode((string) $response->getContent(), true);
        self::assertSame([500, 'INTERNAL', $span->getContext()->getTraceId()], [$response->getStatusCode(), $body['code'] ?? null, $body['trace_id'] ?? null]);
        self::assertStringNotContainsString('database exploded', (string) $response->getContent(), 'no internal detail leaks');

        rewind($stream);
        $line = (string) stream_get_contents($stream);
        self::assertStringContainsString('ERROR catalog trace='.$span->getContext()->getTraceId(), $line);
        self::assertStringContainsString('RuntimeException: database exploded', $line);

        $records = array_values([...$this->logs->getStorage()]);
        self::assertCount(1, $records);
        $record = $records[0];
        \assert($record instanceof ReadableLogRecord);
        self::assertSame(['ERROR', 'unexpected error on GET /api/v1/boom', \RuntimeException::class], [$record->getSeverityText(), $record->getBody(), $record->getAttributes()->get('exception.type')]);
        self::assertSame($span->getContext()->getTraceId(), $record->getSpanContext()?->getTraceId(), 'the log opens its trace in Grafana');
    }

    public function testTheTraceContextTravelsInAMessage(): void
    {
        $span = Telemetry::tracer()->spanBuilder('request')->startSpan();
        $scope = $span->activate();
        $envelope = ['id' => 'e1', 'type' => 'catalog.product.created.v1'] + Telemetry::carrier();
        $scope->detach();
        $span->end();

        self::assertMatchesRegularExpression('/^00-'.$span->getContext()->getTraceId().'-[0-9a-f]{16}-[0-9a-f]{2}$/', $envelope['traceparent'] ?? '');
        $child = Telemetry::tracer()->spanBuilder('process')->setParent(Telemetry::extract($envelope))->startSpan();
        self::assertSame($span->getContext()->getTraceId(), $child->getContext()->getTraceId());
        $child->end();
        self::assertSame([], Telemetry::carrier(), 'outside a span there is nothing to propagate');
    }

    public function testLogsBelowTheLevelAreDropped(): void
    {
        $stream = fopen('php://memory', 'w+');
        \assert(is_resource($stream));
        $logger = new Logger('catalog', 'WARNING', $stream);
        $logger->info('quiet');
        $logger->warning('stock of {sku} is low', ['sku' => 'WAX-1', 'shop_id' => self::SHOP]);
        rewind($stream);
        $out = (string) stream_get_contents($stream);
        self::assertStringNotContainsString('quiet', $out);
        self::assertStringContainsString('WARNING catalog trace=- span=- stock of WAX-1 is low {"sku":"WAX-1","shop_id":"'.self::SHOP.'"}', $out);
    }
}
