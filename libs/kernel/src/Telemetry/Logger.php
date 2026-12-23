<?php

declare(strict_types=1);

namespace Gnango\Kernel\Telemetry;

use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\API\Logs\Severity;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * The services' PSR-3 logger. Each record goes to OpenTelemetry (Loki in Grafana, with the trace and span ids of the
 * current span, so a log opens its trace) and, as one line, to stderr (`podman logs`, `kubectl logs`):
 * `2026-12-05T10:00:00+00:00 ERROR sales trace=… span=… message {"context"}`. Context values are attributes; an
 * `exception` is recorded with its type and message, never its arguments.
 */
final class Logger extends AbstractLogger
{
    private const ORDER = [
        LogLevel::DEBUG => 0, LogLevel::INFO => 1, LogLevel::NOTICE => 2, LogLevel::WARNING => 3,
        LogLevel::ERROR => 4, LogLevel::CRITICAL => 5, LogLevel::ALERT => 6, LogLevel::EMERGENCY => 7,
    ];

    /** @var resource|null */
    private $stream;

    /** @param resource|null $stream defaults to stderr (stdout is the response body under the built-in server) */
    public function __construct(private readonly string $channel, private readonly string $minimum = LogLevel::INFO, $stream = null)
    {
        // STDERR only exists in the CLI: under the built-in server or PHP-FPM, open the stream
        $this->stream = $stream ?? (defined('STDERR') ? \STDERR : (@fopen('php://stderr', 'w') ?: null));
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $level = is_string($level) && isset(self::ORDER[$level]) ? $level : LogLevel::INFO;
        if (self::ORDER[$level] < (self::ORDER[strtolower($this->minimum)] ?? 1)) {
            return;
        }
        $text = self::interpolate((string) $message, $context);
        $attributes = ['log.channel' => $this->channel];
        $extra = [];
        foreach ($context as $key => $value) {
            if ($key === 'exception' && $value instanceof \Throwable) {
                $attributes['exception.type'] = $value::class;
                $attributes['exception.message'] = $value->getMessage();
                $extra['exception'] = $value::class.': '.$value->getMessage();
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $attributes[(string) $key] = $value;
                $extra[(string) $key] = $value;
            } elseif ($value instanceof \Stringable) {
                $attributes[(string) $key] = (string) $value;
                $extra[(string) $key] = (string) $value;
            }
        }
        try {
            Telemetry::logger('gnango.log')->emit((new LogRecord($text))
                ->setSeverityNumber(Severity::fromPsr3($level))
                ->setSeverityText(strtoupper($level))
                ->setAttributes(array_filter($attributes, static fn (mixed $v): bool => $v !== null)));
        } catch (\Throwable) {
            // observability never breaks the service
        }
        if ($this->stream !== null) {
            $line = sprintf(
                "%s %s %s trace=%s span=%s %s%s\n",
                date(\DATE_ATOM),
                strtoupper($level),
                $this->channel,
                Telemetry::traceId() ?? '-',
                Telemetry::spanId() ?? '-',
                $text,
                $extra === [] ? '' : ' '.json_encode($extra, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR),
            );
            @fwrite($this->stream, $line);
        }
    }

    /** @param array<mixed> $context */
    private static function interpolate(string $message, array $context): string
    {
        if (!str_contains($message, '{')) {
            return $message;
        }
        $replace = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof \Stringable) {
                $replace['{'.$key.'}'] = (string) $value;
            }
        }

        return strtr($message, $replace);
    }
}
