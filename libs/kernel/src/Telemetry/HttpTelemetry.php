<?php

declare(strict_types=1);

namespace Gnango\Kernel\Telemetry;

use Gnango\Kernel\Error\DomainError;
use Gnango\Kernel\Id\Ids;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ScopeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * One SERVER span per request, continuing the caller's trace (`traceparent` from the gateway or the web app), named
 * after the route template (`GET /api/v1/orders/{id}`), with the status, the shop and unexpected errors. The answer
 * carries `X-Trace-Id` and `X-Request-Id`; the duration goes to the `http.server.request.duration` histogram. `/health`
 * is not traced.
 */
final class HttpTelemetry implements EventSubscriberInterface
{
    private const UNTRACED = ['/health', '/ready'];

    private ?SpanInterface $span = null;
    private ?ScopeInterface $scope = null;
    private float $started = 0.0;
    private string $requestId = '';
    private ?HistogramInterface $duration = null;

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['start', 1024], // before routing: the span covers it
            KernelEvents::EXCEPTION => ['failed', 16],
            KernelEvents::RESPONSE => ['answer', -1024], // after every other listener: the final status
            KernelEvents::FINISH_REQUEST => ['finish', -1024],
            KernelEvents::TERMINATE => ['flush', -1024],
        ];
    }

    public function start(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || in_array($request->getPathInfo(), self::UNTRACED, true)) {
            return;
        }
        $this->started = microtime(true);
        $incoming = (string) $request->headers->get('X-Request-Id', '');
        $this->requestId = preg_match('/^[A-Za-z0-9._-]{1,128}$/', $incoming) === 1 ? $incoming : Ids::new();
        $parent = Telemetry::extract(['traceparent' => $request->headers->get('traceparent'), 'tracestate' => $request->headers->get('tracestate')]);
        $this->span = Telemetry::tracer('gnango.http')->spanBuilder($request->getMethod() !== '' ? $request->getMethod() : 'HTTP')
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setParent($parent)
            ->setAttribute('http.request.method', $request->getMethod())
            ->setAttribute('url.path', $request->getPathInfo())
            ->setAttribute('url.scheme', $request->getScheme())
            ->setAttribute('server.address', $request->getHost())
            ->setAttribute('user_agent.original', (string) $request->headers->get('User-Agent', ''))
            ->setAttribute('gnango.request_id', $this->requestId)
            ->startSpan();
        $shop = $request->headers->get('X-Gnango-Shop-Id');
        if (is_string($shop) && $shop !== '') {
            $this->span->setAttribute('gnango.shop_id', $shop);
        }
        $this->scope = $this->span->activate();
    }

    public function failed(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        if ($this->span === null || !$event->isMainRequest() || $e instanceof DomainError) {
            return; // an expected refusal (validation, not found…) is not an error of the service
        }
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
            return;
        }
        $this->span->recordException($e);
    }

    public function answer(ResponseEvent $event): void
    {
        if ($this->span === null || !$event->isMainRequest()) {
            return;
        }
        $response = $event->getResponse();
        $status = $response->getStatusCode();
        $route = self::route($event->getRequest());
        $this->span->setAttribute('http.response.status_code', $status);
        $event->getRequest()->attributes->set('_gnango_status', $status);
        if ($route !== null) {
            $this->span->setAttribute('http.route', $route);
            $this->span->updateName($event->getRequest()->getMethod().' '.$route);
        }
        if ($status >= 500) {
            $this->span->setStatus(StatusCode::STATUS_ERROR);
        }
        $response->headers->set('X-Request-Id', $this->requestId);
        $context = $this->span->getContext();
        if ($context->isValid()) {
            $response->headers->set('X-Trace-Id', $context->getTraceId());
        }
    }

    public function finish(FinishRequestEvent $event): void
    {
        if ($this->span === null || !$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $route = self::route($request);
        $this->duration ??= Telemetry::meter('gnango.http')->createHistogram('http.server.request.duration', 's', 'Duration of the HTTP requests the service answered');
        $this->duration->record(microtime(true) - $this->started, [
            'http.request.method' => $request->getMethod(),
            'http.route' => $route ?? 'unmatched',
            'http.response.status_code' => $this->statusOf($request->attributes->get('_gnango_status')),
        ]);
        $this->scope?->detach();
        $this->span->end();
        [$this->span, $this->scope] = [null, null];
    }

    public function flush(TerminateEvent $event): void
    {
        Telemetry::flush();
    }

    /** The route template, rebuilt from the matched path and its parameters (`/orders/0192…` → `/orders/{id}`): no PII, low cardinality. */
    private static function route(Request $request): ?string
    {
        if (!is_string($request->attributes->get('_route'))) {
            return null;
        }
        $params = $request->attributes->get('_route_params');
        $byValue = [];
        foreach (is_array($params) ? $params : [] as $name => $value) {
            if (is_string($value) && $value !== '' && !str_starts_with((string) $name, '_')) {
                $byValue[$value] = '{'.$name.'}';
            }
        }
        $segments = array_map(static fn (string $s): string => $byValue[rawurldecode($s)] ?? $s, explode('/', $request->getPathInfo()));

        return implode('/', $segments);
    }

    private function statusOf(mixed $status): int
    {
        return is_int($status) ? $status : 0;
    }
}
