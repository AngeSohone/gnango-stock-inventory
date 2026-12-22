<?php

declare(strict_types=1);

namespace Gnango\Marketing\Tests;

use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Tests\ApiTestCase;
use Gnango\Marketing\Application\PageClient;
use Gnango\Marketing\Application\PublishDuePosts;
use Gnango\Marketing\Domain\Network;
use Gnango\Marketing\Infrastructure\FakePageClient;
use Gnango\Marketing\Kernel;

final class MarketingApiTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    private function shopCreated(): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['account.shop.created.v1']([
            'id' => 'evt-1', 'type' => 'account.shop.created.v1', 'source' => 'account', 'shopid' => self::SHOP,
            'data' => ['shop_id' => self::SHOP, 'name' => 'Boutique Awa', 'currency' => 'XOF'],
        ]);
    }

    private function connect(bool $instagram = true): void
    {
        $body = ['page_id' => '1234567890', 'page_name' => 'Boutique Awa'] + ($instagram ? ['instagram_id' => '9876543210', 'instagram_name' => 'awa.shop'] : []);
        [$status] = $this->call('PUT', '/api/v1/social/page', $body, $this->as('owner', self::SHOP));
        self::assertSame(200, $status);
    }

    private function runJob(): int
    {
        return $this->kernel->getContainer()->get(PublishDuePosts::class)();
    }

    private function fake(): FakePageClient
    {
        $client = $this->kernel->getContainer()->get(PageClient::class);
        \assert($client instanceof FakePageClient);

        return $client;
    }

    public function testAPostPublishedNowGoesToBothNetworksWhenTheJobRuns(): void
    {
        $this->shopCreated();
        $this->connect();
        [$status, $post] = $this->call('POST', '/api/v1/social/posts', ['text' => 'Arrivage de wax', 'networks' => ['facebook', 'instagram'], 'publish_now' => true], $this->as('owner', self::SHOP));
        self::assertSame([201, 'scheduled'], [$status, $post['status']]);

        self::assertSame(1, $this->runJob());
        self::assertSame(0, $this->runJob(), 'a published post is not sent twice');
        [, $read] = $this->call('GET', '/api/v1/social/posts/'.$post['id'], null, $this->as('owner', self::SHOP));
        self::assertSame('published', $read['status']);
        self::assertSame(['1234567890', '9876543210'], array_column($this->fake()->sent, 'account'));
        self::assertSame('marketing.social.post.published.v1', $this->events()->published()[0]->type());
    }

    public function testOneNetworkRefusingMakesItPartialAndBothRefusingMakesItFailed(): void
    {
        $this->shopCreated();
        $this->connect();
        $this->fake()->refuse = [Network::INSTAGRAM];
        $this->call('POST', '/api/v1/social/posts', ['text' => 'A', 'networks' => ['facebook', 'instagram'], 'publish_now' => true], $this->as('owner', self::SHOP));
        $this->runJob();
        $this->fake()->refuse = [Network::FACEBOOK, Network::INSTAGRAM];
        $this->call('POST', '/api/v1/social/posts', ['text' => 'B', 'networks' => ['facebook'], 'publish_now' => true], $this->as('owner', self::SHOP));
        $this->runJob();

        [, $list] = $this->call('GET', '/api/v1/social/posts', null, $this->as('owner', self::SHOP));
        self::assertSame(['failed', 'partial'], array_column($list['items'], 'status'));
        self::assertSame('the network refused the post', $list['items'][0]['results'][0]['error']);
    }

    public function testADraftAndAFuturePostAreNotSentYet(): void
    {
        $this->shopCreated();
        $this->connect();
        $this->call('POST', '/api/v1/social/posts', ['text' => 'Brouillon', 'networks' => ['facebook']], $this->as('owner', self::SHOP));
        $future = (new \DateTimeImmutable('+2 days'))->format(\DATE_ATOM);
        [$status, $post] = $this->call('POST', '/api/v1/social/posts', ['text' => 'Plus tard', 'networks' => ['facebook'], 'scheduled_at' => $future], $this->as('owner', self::SHOP));
        self::assertSame([201, 'scheduled'], [$status, $post['status']]);
        self::assertSame(0, $this->runJob());
        self::assertSame([], $this->fake()->sent);
    }

    public function testAnUnlinkedNetworkIs409AndAPastTimeIs422(): void
    {
        $this->shopCreated();
        $this->connect(instagram: false);
        [$status, $error] = $this->call('POST', '/api/v1/social/posts', ['text' => 'x', 'networks' => ['instagram']], $this->as('owner', self::SHOP));
        self::assertSame(409, $status);
        self::assertSame('CHANNEL_NOT_LINKED', $error['error']['code'] ?? $error['code'] ?? null);
        [$status] = $this->call('POST', '/api/v1/social/posts', ['text' => 'x', 'networks' => ['facebook'], 'scheduled_at' => '2020-01-01T00:00:00+00:00'], $this->as('owner', self::SHOP));
        self::assertSame(422, $status);
        [$status] = $this->call('POST', '/api/v1/social/posts', ['text' => 'x', 'networks' => ['tiktok']], $this->as('owner', self::SHOP));
        self::assertSame(422, $status);
    }

    public function testOnlyTheOwnerUsesTheSocialSpace(): void
    {
        $this->shopCreated();
        foreach ([['GET', '/api/v1/social/posts', null], ['POST', '/api/v1/social/posts', ['text' => 'x', 'networks' => ['facebook']]], ['PUT', '/api/v1/social/page', ['page_id' => '1234567890', 'page_name' => 'x']]] as [$method, $uri, $body]) {
            [$status] = $this->call($method, $uri, $body, $this->as('vendor', self::SHOP));
            self::assertSame(403, $status);
        }
    }

    public function testConnectingAPageNeedsAKnownShopAndValidIds(): void
    {
        [$status] = $this->call('PUT', '/api/v1/social/page', ['page_id' => '1234567890', 'page_name' => 'x'], $this->as('owner', self::SHOP));
        self::assertSame(404, $status, 'no account.shop.created.v1 received yet');
        $this->shopCreated();
        [$status] = $this->call('PUT', '/api/v1/social/page', ['page_id' => 'abc', 'page_name' => 'x'], $this->as('owner', self::SHOP));
        self::assertSame(422, $status);
    }
}
