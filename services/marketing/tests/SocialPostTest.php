<?php

declare(strict_types=1);

namespace Gnango\Marketing\Tests;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Marketing\Domain\Network;
use Gnango\Marketing\Domain\NetworkResult;
use Gnango\Marketing\Domain\PostStatus;
use Gnango\Marketing\Domain\SocialPost;
use PHPUnit\Framework\TestCase;

final class SocialPostTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
    }

    private function post(?\DateTimeImmutable $at = null, string $text = 'Nouvelle collection'): SocialPost
    {
        return SocialPost::create(self::SHOP, $text, [Network::FACEBOOK, Network::INSTAGRAM, Network::FACEBOOK], $this->now, null, $at);
    }

    public function testWithoutATimeItIsADraftAndWithOneItIsScheduled(): void
    {
        self::assertSame(PostStatus::DRAFT, $this->post()->status());
        $scheduled = $this->post($this->now->modify('+1 hour'));
        self::assertSame(PostStatus::SCHEDULED, $scheduled->status());
        self::assertFalse($scheduled->isDue($this->now));
        self::assertTrue($scheduled->isDue($this->now->modify('+1 hour')));
        self::assertCount(2, $scheduled->networks, 'a repeated network counts once');
    }

    public function testBadInputIsRefused(): void
    {
        foreach ([['  ', null], [str_repeat('x', 2201), null], ['ok', $this->now->modify('-1 minute')]] as [$text, $at]) {
            try {
                $this->post($at, $text);
                self::fail('expected InvalidValue');
            } catch (InvalidValue) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidValue::class);
        SocialPost::create(self::SHOP, 'ok', [], $this->now, null);
    }

    public function testTheOutcomeDependsOnWhatEachNetworkAnswered(): void
    {
        $ok = new NetworkResult(Network::FACEBOOK, 'fb_1');
        $no = new NetworkResult(Network::INSTAGRAM, null, 'refused');
        foreach ([[[$ok, new NetworkResult(Network::INSTAGRAM, 'ig_1')], PostStatus::PUBLISHED, 1], [[$ok, $no], PostStatus::PARTIAL, 1], [[$no], PostStatus::FAILED, 0]] as [$results, $status, $events]) {
            $post = $this->post($this->now);
            $post->recordResults($results, $this->now);
            self::assertSame($status, $post->status());
            self::assertCount($events, $post->pullEvents());
            self::assertSame(2, $post->version());
        }
    }

    public function testOnlyAScheduledPostCanBePublished(): void
    {
        $this->expectException(InvalidValue::class);
        $this->post()->recordResults([new NetworkResult(Network::FACEBOOK, 'x')], $this->now);
    }
}
