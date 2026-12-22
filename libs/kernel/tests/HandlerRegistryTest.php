<?php

declare(strict_types=1);

namespace Gnango\Kernel\Tests;

use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Messaging\InMemoryInbox;
use Gnango\Kernel\Persistence\InMemoryUnitOfWork;
use PHPUnit\Framework\TestCase;

final class HandlerRegistryTest extends TestCase
{
    public function testAMessageDeliveredTwiceIsHandledOnce(): void
    {
        $calls = [];
        $registry = new HandlerRegistry(
            ['demo.thing.happened.v1' => static function (array $envelope) use (&$calls): void {
                $calls[] = $envelope['id'];
            }],
            new InMemoryUnitOfWork(),
            new InMemoryInbox(),
            'catalog',
        );
        $handle = $registry->callables()['demo.thing.happened.v1'];
        $envelope = ['id' => 'e1', 'type' => 'demo.thing.happened.v1', 'shopid' => '0192e3a0-0000-7000-8000-0000000000a1', 'data' => []];

        $handle($envelope);
        $handle($envelope);
        $handle([...$envelope, 'id' => 'e2']);

        self::assertSame(['e1', 'e2'], $calls);
    }
}
