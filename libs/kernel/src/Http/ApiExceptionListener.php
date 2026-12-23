<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Gnango\Kernel\Error\DomainError;
use Gnango\Kernel\Telemetry\Telemetry;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Every error leaves as `{"code", "message", "details"}` with the right status: no stack trace, no framework page.
 * Inside a trace the body also carries `trace_id`, to quote to support. An unexpected error is logged and answered
 * `500 INTERNAL`.
 */
#[AsEventListener(event: 'kernel.exception')]
final class ApiExceptionListener
{
    public function __construct(private readonly LoggerInterface $logger = new NullLogger())
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        if ($e instanceof DomainError) {
            $event->setResponse(new JsonResponse(self::body($e->code(), $e->getMessage(), $e->details()), $e->status()));

            return;
        }
        if ($e instanceof HttpExceptionInterface) {
            $event->setResponse(new JsonResponse(
                self::body('HTTP_'.$e->getStatusCode(), $e->getMessage(), []),
                $e->getStatusCode(),
                $e->getHeaders(),
            ));

            return;
        }
        $this->logger->error('unexpected error on {method} {path}', [
            'method' => $event->getRequest()->getMethod(),
            'path' => $event->getRequest()->getPathInfo(),
            'exception' => $e,
        ]);
        $event->setResponse(new JsonResponse(self::body('INTERNAL', 'Something went wrong. Quote the trace id to support.', []), 500));
    }

    /**
     * @param array<mixed> $details
     *
     * @return array<string, mixed>
     */
    private static function body(string $code, string $message, array $details): array
    {
        $body = ['code' => $code, 'message' => $message, 'details' => $details];
        if (($trace = Telemetry::traceId()) !== null) {
            $body['trace_id'] = $trace;
        }

        return $body;
    }
}
