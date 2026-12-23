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
        TestTokens::install();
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

    /**
     * What the gateway forwards for a caller in a shop: their access token, and the shop and role account's authz found.
     * `admin` is a platform administrator (realm role in the token, no shop).
     *
     * @return array<string, string>
     */
    protected function as(string $role, ?string $shop = null, string $user = '0192e3a0-0000-7000-8000-000000000001'): array
    {
        if ($role === 'admin') {
            return $this->signedIn($user, admin: true);
        }
        $headers = $this->signedIn($user) + ['X-Gnango-Role' => $role];
        if ($shop !== null) {
            $headers['X-Gnango-Shop-Id'] = $shop;
        }

        return $headers;
    }

    /**
     * A signed-in user without a shop context (their shops, opening one, an invitation): only the token.
     *
     * @return array<string, string>
     */
    protected function signedIn(string $user, ?string $email = null, bool $verified = false, ?string $name = null, bool $admin = false): array
    {
        $claims = ['email_verified' => $verified, 'realm_access' => ['roles' => $admin ? ['default-roles-gnango', 'admin'] : ['default-roles-gnango']]];
        if ($email !== null) {
            $claims['email'] = $email;
        }
        if ($name !== null) {
            $claims['name'] = $name;
        }

        return ['Authorization' => 'Bearer '.TestTokens::for($user, $claims)];
    }

    protected function events(): InMemoryEventBus
    {
        $bus = $this->kernel->getContainer()->get(EventBus::class);
        \assert($bus instanceof InMemoryEventBus);

        return $bus;
    }
}
