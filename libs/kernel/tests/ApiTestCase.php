<?php

declare(strict_types=1);

namespace Gnango\Kernel\Tests;

use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Event\InMemoryEventBus;
use Gnango\Kernel\Http\ServiceKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** Drives a service's kernel in-process with real HTTP requests: no server, no network. */
abstract class ApiTestCase extends TestCase
{
    protected ServiceKernel $kernel;

    /** @var array<string, string> headers of the last response, lower-cased names */
    protected array $responseHeaders = [];

    abstract protected function createKernel(): ServiceKernel;

    protected function setUp(): void
    {
        $this->kernel = $this->createKernel();
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $headers
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    protected function call(string $method, string $uri, ?array $body = null, array $headers = []): array
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $server['CONTENT_TYPE'] = 'application/json';
        $request = Request::create($uri, $method, [], [], [], $server, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        $response = $this->kernel->handle($request);
        $this->responseHeaders = [];
        foreach ($response->headers->allPreserveCase() as $name => $values) {
            $this->responseHeaders[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }
        $decoded = json_decode((string) $response->getContent(), true);

        return [$response->getStatusCode(), is_array($decoded) ? $decoded : []];
    }

    /** @return array<string, string> */
    protected function as(string $role, ?string $shop = null, string $user = '0192e3a0-0000-7000-8000-000000000001'): array
    {
        $headers = ['X-Gnango-User-Id' => $user, 'X-Gnango-Role' => $role];
        if ($shop !== null) {
            $headers['X-Gnango-Shop-Id'] = $shop;
        }

        return $headers;
    }

    protected function events(): InMemoryEventBus
    {
        $bus = $this->kernel->getContainer()->get(EventBus::class);
        \assert($bus instanceof InMemoryEventBus);

        return $bus;
    }
}
