<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Gnango\Kernel\Error\DomainError;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Every error leaves as `{"code", "message", "details"}` with the right status: no stack trace, no framework page. */
#[AsEventListener(event: 'kernel.exception')]
final class ApiExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        if ($e instanceof DomainError) {
            $event->setResponse(new JsonResponse(
                ['code' => $e->code(), 'message' => $e->getMessage(), 'details' => $e->details()],
                $e->status(),
            ));

            return;
        }
        if ($e instanceof HttpExceptionInterface) {
            $event->setResponse(new JsonResponse(
                ['code' => 'HTTP_'.$e->getStatusCode(), 'message' => $e->getMessage(), 'details' => []],
                $e->getStatusCode(),
                $e->getHeaders(),
            ));
        }
    }
}
