<?php

declare(strict_types=1);

namespace Gnango\Kernel\Telemetry;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Logs\LoggerInterface;
use OpenTelemetry\API\Logs\LoggerProviderInterface;
use OpenTelemetry\API\Logs\NoopLoggerProvider;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
use OpenTelemetry\API\Trace\NoopTracerProvider;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Contrib\Otlp\LogsExporter;
use OpenTelemetry\Contrib\Otlp\MetricExporter;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\BatchLogRecordProcessor;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\Sampler\TraceIdRatioBasedSampler;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

/**
 * Traces, metrics and logs with OpenTelemetry, exported over OTLP to the collector, which routes them to Grafana
 * (Tempo, Prometheus/Mimir, Loki): the PHP side of the Python services' ADR-0008. Without an endpoint, spans still
 * get ids (logs, error bodies, `X-Trace-Id`) but nothing leaves the process. Until it is set up, everything is a no-op.
 */
final class Telemetry
{
    public const NAMESPACE = 'gnango';

    private static ?TracerProviderInterface $tracers = null;
    private static ?MeterProviderInterface $meters = null;
    private static ?LoggerProviderInterface $loggers = null;
    private static bool $configured = false;

    /**
     * From the environment: `OTEL_EXPORTER_OTLP_ENDPOINT` (e.g. `http://otel-collector:4318`; empty: no export),
     * `OTEL_EXPORTER_OTLP_PROTOCOL` (`http/protobuf` or `http/json`), `OTEL_TRACES_SAMPLE_RATIO` (0 to 1, default 1),
     * `SERVICE_VERSION`, `APP_ENV`. Idempotent: the first call wins.
     */
    public static function setUpFromEnvironment(string $service): void
    {
        if (self::$configured) {
            return;
        }
        $env = static function (string $name, string $default = ''): string {
            $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

            return is_string($value) && $value !== '' ? $value : $default;
        };
        $ratio = (float) $env('OTEL_TRACES_SAMPLE_RATIO', '1');
        self::setUp(
            $service,
            $env('SERVICE_VERSION', '0.1.0'),
            $env('APP_ENV', 'prod'),
            $env('OTEL_EXPORTER_OTLP_ENDPOINT'),
            max(0.0, min(1.0, $ratio)),
            $env('OTEL_EXPORTER_OTLP_PROTOCOL', 'http/protobuf'),
        );
    }

    public static function setUp(string $service, string $version, string $environment, string $endpoint, float $sampleRatio = 1.0, string $protocol = 'http/protobuf'): void
    {
        $resource = self::resource($service, $version, $environment);
        $sampler = new ParentBased(new TraceIdRatioBasedSampler($sampleRatio));
        if ($endpoint === '') {
            self::install(new TracerProvider([], $sampler, $resource), new NoopMeterProvider(), new NoopLoggerProvider());

            return;
        }
        $base = rtrim($endpoint, '/');
        $type = $protocol === 'http/json' ? 'application/json' : 'application/x-protobuf';
        $transports = new OtlpHttpTransportFactory();
        $clock = Clock::getDefault();
        $tracers = new TracerProvider([new BatchSpanProcessor(new SpanExporter($transports->create($base.'/v1/traces', $type)), $clock)], $sampler, $resource);
        $meters = MeterProvider::builder()->setResource($resource)
            ->addReader(new ExportingReader(new MetricExporter($transports->create($base.'/v1/metrics', $type))))->build();
        $loggers = LoggerProvider::builder()->setResource($resource)
            ->addLogRecordProcessor(new BatchLogRecordProcessor(new LogsExporter($transports->create($base.'/v1/logs', $type)), $clock, scheduledDelayMillis: 1000))->build();
        self::install($tracers, $meters, $loggers);
        register_shutdown_function(static function (): void { self::shutdown(); });
    }

    public static function resource(string $service, string $version, string $environment): ResourceInfo
    {
        return ResourceInfo::create(Attributes::create([
            'service.name' => $service,
            'service.namespace' => self::NAMESPACE,
            'service.version' => $version,
            'deployment.environment.name' => $environment,
        ]));
    }

    /** Tests install providers with in-memory exporters, then `reset()`. */
    public static function install(TracerProviderInterface $tracers, MeterProviderInterface $meters, LoggerProviderInterface $loggers): void
    {
        [self::$tracers, self::$meters, self::$loggers, self::$configured] = [$tracers, $meters, $loggers, true];
    }

    public static function reset(): void
    {
        [self::$tracers, self::$meters, self::$loggers, self::$configured] = [null, null, null, false];
    }

    public static function tracer(string $scope = 'gnango'): TracerInterface
    {
        return (self::$tracers ??= new NoopTracerProvider())->getTracer($scope);
    }

    public static function meter(string $scope = 'gnango'): MeterInterface
    {
        return (self::$meters ??= new NoopMeterProvider())->getMeter($scope);
    }

    public static function logger(string $scope = 'gnango'): LoggerInterface
    {
        return (self::$loggers ??= new NoopLoggerProvider())->getLogger($scope);
    }

    /** The current trace id (32 hex), null outside a recorded span: quoted to support in error bodies and logs. */
    public static function traceId(): ?string
    {
        $context = Span::getCurrent()->getContext();

        return $context->isValid() ? $context->getTraceId() : null;
    }

    public static function spanId(): ?string
    {
        $context = Span::getCurrent()->getContext();

        return $context->isValid() ? $context->getSpanId() : null;
    }

    /**
     * The W3C trace context of the current span (`traceparent`, `tracestate`), to put in a message so the consumer's
     * span joins the producer's trace.
     *
     * @return array<string, string>
     */
    public static function carrier(): array
    {
        $carrier = [];
        TraceContextPropagator::getInstance()->inject($carrier);

        return $carrier;
    }

    /** @param array<string, mixed> $carrier headers or an envelope holding `traceparent` / `tracestate` */
    public static function extract(array $carrier): ContextInterface
    {
        $headers = [];
        foreach (['traceparent', 'tracestate'] as $key) {
            if (isset($carrier[$key]) && is_string($carrier[$key])) {
                $headers[$key] = $carrier[$key];
            }
        }

        return TraceContextPropagator::getInstance()->extract($headers);
    }

    /** Sends what is buffered (end of a request, a worker's idle moment). Never throws. */
    public static function flush(): void
    {
        try {
            foreach ([self::$tracers, self::$meters, self::$loggers] as $provider) {
                if ($provider !== null && method_exists($provider, 'forceFlush')) {
                    $provider->forceFlush();
                }
            }
        } catch (\Throwable) {
            // the collector is down: observability must never break the service
        }
    }

    public static function shutdown(): void
    {
        try {
            foreach ([self::$tracers, self::$meters, self::$loggers] as $provider) {
                if ($provider !== null && method_exists($provider, 'shutdown')) {
                    $provider->shutdown();
                }
            }
        } catch (\Throwable) {
        }
    }
}
