<?php

declare(strict_types=1);

namespace Gnango\Marketing\Tests;

use Gnango\Kernel\Money\Money;
use Gnango\Marketing\Domain\Campaign;
use Gnango\Marketing\Domain\CampaignItem;
use Gnango\Marketing\Domain\CampaignStatus;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\MarketingError;
use Gnango\Marketing\Domain\NetworkResult;
use Gnango\Marketing\Domain\PostStatus;
use Gnango\Marketing\Domain\Publication;
use Gnango\Marketing\Domain\ShopProfile;
use Gnango\Marketing\Domain\SocialPost;
use PHPUnit\Framework\TestCase;

final class DomainTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const V1 = '0192e3a0-0000-7000-8000-0000000000b1';
    private const V2 = '0192e3a0-0000-7000-8000-0000000000b2';

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
    }

    private function item(string $variant = self::V1, ?int $quantity = 2, bool $complete = true): CampaignItem
    {
        return new CampaignItem($variant, $complete ? 'p1' : null, 'Pagne', $quantity, 'SKU', null, null, $complete ? Money::of(15000, 'XOF') : null, $complete ? 'https://cdn.example/a.jpg' : null);
    }

    public function testLinkingValidatesEveryIdAndForgetsWhatChanged(): void
    {
        $shop = new ShopProfile(self::SHOP);
        $shop->link('1234567890', '1234567891', 'tt-shop_1', '120363111111111111@newsletter', ['instagram' => '@awa', 'x' => 'https://twitter.com/awa']);
        self::assertSame(['1234567890', '1234567891', 'tt-shop_1'], $shop->linkedIds());
        self::assertSame('120363111111111111@newsletter', $shop->whatsappChannelId);

        $shop->attach(Channel::FACEBOOK, '1234567890');
        $shop->attach(Channel::TIKTOK, 'tt-shop_1');
        self::assertSame(['facebook', 'tiktok'], $shop->loginVerified);
        $shop->link('1234567890', '1234567891', 'another-1', null, []);
        self::assertSame(['facebook'], $shop->loginVerified, 'a channel whose id was changed by an admin is no longer proved by login');
        self::assertSame([], $shop->socialProfiles);

        foreach ([['abc', null, null], [null, '12 34', null], [null, null, 'a b']] as $ids) {
            try {
                (new ShopProfile(self::SHOP))->link(...$ids);
                self::fail('an invalid id is refused');
            } catch (MarketingError $e) {
                self::assertSame('INVALID_SOCIAL_ACCOUNT', $e->code());
            }
        }
    }

    public function testOtherNetworksAcceptAHandleOrALinkOnTheirOwnDomain(): void
    {
        self::assertSame(['telegram' => 'https://t.me/awa', 'youtube' => '@awa'], ShopProfile::cleanProfiles(['telegram' => 'https://t.me/awa', 'youtube' => '@awa', 'x' => '  ']));
        foreach ([['instagram' => 'https://evil.example/awa'], ['instagram' => 'http://instagram.com/awa'], ['myspace' => '@awa'], ['tiktok' => 'https://notinstagram.com.evil.example/x']] as $bad) {
            try {
                ShopProfile::cleanProfiles($bad);
                self::fail('refused');
            } catch (MarketingError $e) {
                self::assertSame('INVALID_SOCIAL_ACCOUNT', $e->code());
            }
        }
    }

    public function testDetachingTheLastCatalogueDropsTheMetaTokenAndTikTokTheirs(): void
    {
        $shop = new ShopProfile(self::SHOP);
        $shop->attach(Channel::FACEBOOK, '1234567890');
        $shop->attach(Channel::TIKTOK, 'tt-1');
        $shop->setMetaToken('sealed', '…abcd', $this->now()->modify('+10 days'));
        $shop->setTiktokToken('bundle', $this->now()->modify('+7 days'));
        self::assertTrue($shop->hasTokenFor(Channel::FACEBOOK) && $shop->hasTokenFor(Channel::TIKTOK));

        $shop->detach(Channel::TIKTOK);
        self::assertFalse($shop->hasTokenFor(Channel::TIKTOK));
        self::assertTrue($shop->hasTokenFor(Channel::FACEBOOK));
        $shop->detach(Channel::FACEBOOK);
        self::assertNull($shop->metaTokenSealed);
        self::assertNull($shop->metaTokenExpiresAt);
    }

    public function testTokensExpire(): void
    {
        $shop = new ShopProfile(self::SHOP);
        $shop->setMetaToken('sealed', '…abcd', $this->now()->modify('+1 day'));
        self::assertTrue($shop->metaTokenUsable($this->now()));
        self::assertFalse($shop->metaTokenUsable($this->now()->modify('+2 days')));
        $shop->setMetaToken('sealed', '…abcd'); // an admin's token does not expire
        self::assertTrue($shop->metaTokenUsable($this->now()->modify('+2 years')));
    }

    public function testPlanFeaturesDecideWhichChannelsAreIncluded(): void
    {
        $shop = new ShopProfile(self::SHOP);
        $shop->features = ['social.facebook'];
        self::assertSame([true, false, false], [$shop->includes(Channel::FACEBOOK), $shop->includes(Channel::WHATSAPP), $shop->includes(Channel::TIKTOK)]);
    }

    public function testThePageAndInstagramAreConnectedTogether(): void
    {
        $shop = new ShopProfile(self::SHOP);
        self::assertSame([], $shop->networksConnected());
        $shop->connectPage('page-1', 'Awa', 'sealed', 'ig-1', 'awa');
        self::assertSame(['facebook', 'instagram'], $shop->networksConnected());
        $shop->connectPage('page-1', 'Awa', 'sealed');
        self::assertSame(['facebook'], $shop->networksConnected());
        $shop->disconnectPage();
        self::assertSame([], $shop->networksConnected());
    }

    public function testACampaignKeepsAReceptionsQuantitiesAndPublishesOnlyCompleteProducts(): void
    {
        $campaign = Campaign::draft(self::SHOP, 's1', $this->now(), [$this->item(self::V1, 4), $this->item(self::V2, 0), $this->item('v3', 1, complete: false)]);
        self::assertSame([self::V1, 'v3'], array_map(static fn (CampaignItem $i): string => $i->variantId, $campaign->items), 'nothing received, nothing listed');
        self::assertSame('marketing.campaign.drafted.v1', $campaign->pullEvents()[0]->type());
        self::assertSame([self::V1], array_map(static fn (CampaignItem $i): string => $i->variantId, $campaign->publishable()));
        self::assertSame(['unknown_product', 'no_price', 'no_image'], $campaign->items[1]->problems());

        $campaign->addReceived([$this->item(self::V1, 3)]);
        self::assertSame(7, $campaign->items[0]->quantity);
        $campaign->refresh([self::V1 => new CampaignItem(self::V1, 'p1', 'Nouveau titre', 99, 'SKU', null, null, Money::of(20000, 'XOF'), 'https://cdn.example/b.jpg')]);
        self::assertSame(['Nouveau titre', 7], [$campaign->items[0]->title, $campaign->items[0]->quantity], 'details follow the product, the quantity stays the reception\'s');
    }

    public function testPublishingRecordsThePublicationAndTheNextVersion(): void
    {
        $campaign = Campaign::forProduct(self::SHOP, 'p1', $this->now(), [$this->item(self::V1, null)]);
        $campaign->pullEvents();
        $campaign->recordPublication(new Publication(Channel::FACEBOOK, $this->now(), 'u1', [self::V1 => 'x'], ['v9' => 'no']));
        self::assertSame(CampaignStatus::PUBLISHED, $campaign->status());
        $event = $campaign->pullEvents()[0];
        self::assertSame(['marketing.campaign.published.v1', 2], [$event->type(), $event->aggregateVersion()]);
        self::assertSame(self::V1, array_key_first($campaign->lastPublication(Channel::FACEBOOK)?->published ?? []));
        self::assertNull($campaign->lastPublication(Channel::TIKTOK));

        $failed = Campaign::forCatalog(self::SHOP, $this->now(), [$this->item(self::V1, null)]);
        $failed->recordPublication(new Publication(Channel::TIKTOK, $this->now(), 'u1', [], [self::V1 => 'refused']));
        self::assertSame(CampaignStatus::DRAFT, $failed->status(), 'nothing published, still a draft');
    }

    public function testPublicationsSurviveStorage(): void
    {
        $p = new Publication(Channel::WHATSAPP, $this->now(), 'u1', [self::V1 => 'x'], [self::V2 => 'no'], true);
        self::assertEquals($p, Publication::fromArray(json_decode(json_encode($p->toArray(), JSON_THROW_ON_ERROR), true)));
        $item = $this->item();
        self::assertEquals($item, CampaignItem::fromArray(json_decode(json_encode($item->toArray(), JSON_THROW_ON_ERROR), true)));
    }

    public function testAPostNeedsSomethingToSayAndRealNetworks(): void
    {
        $post = SocialPost::compose(self::SHOP, '  Arrivage  ', ['https://cdn.example/a.jpg', 'https://cdn.example/a.jpg'], ['facebook', 'instagram'], $this->now(), 'u1', 'https://gnango.example/p/1');
        self::assertSame(['Arrivage', ['https://cdn.example/a.jpg'], PostStatus::DRAFT], [$post->text, $post->images, $post->status()]);
        self::assertSame("Arrivage\n\nhttps://gnango.example/p/1", $post->caption());

        $bad = [
            ['', [], ['facebook']], ['x', [], ['instagram']], ['x', [], []], ['x', [], ['myspace']], [str_repeat('x', 2201), [], ['facebook']],
            ['x', ['ftp://x.example/a.jpg'], ['facebook']], ['x', array_map(static fn (int $n): string => "https://cdn.example/{$n}.jpg", range(1, 11)), ['facebook']],
        ];
        foreach ($bad as [$text, $images, $networks]) {
            try {
                SocialPost::compose(self::SHOP, $text, $images, $networks, $this->now(), 'u1');
                self::fail('refused');
            } catch (MarketingError $e) {
                self::assertSame('INVALID_POST', $e->code());
            }
        }
        $this->expectException(MarketingError::class);
        SocialPost::compose(self::SHOP, 'x', [], ['facebook'], $this->now(), 'u1', scheduledAt: $this->now());
    }

    public function testResultsDecideTheStatus(): void
    {
        $make = fn (): SocialPost => SocialPost::compose(self::SHOP, 'x', ['https://cdn.example/a.jpg'], ['facebook', 'instagram'], $this->now(), 'u1', scheduledAt: $this->now()->modify('+1 hour'));
        $ok = new NetworkResult('facebook', 'f1');
        $no = new NetworkResult('instagram', error: 'refused');

        $both = $make();
        $both->recordResults([$ok, new NetworkResult('instagram', 'i1')], $this->now());
        $one = $make();
        $one->recordResults([$ok, $no], $this->now());
        $none = $make();
        $none->recordResults([new NetworkResult('facebook', error: 'x'), $no], $this->now());
        self::assertSame([PostStatus::PUBLISHED, PostStatus::PARTIAL, PostStatus::FAILED], [$both->status(), $one->status(), $none->status()]);
        self::assertTrue($none->canChange() && !$one->canChange() && !$both->canChange());
        $waiting = $make();
        self::assertFalse($waiting->isDue($this->now()));
        self::assertTrue($waiting->isDue($this->now()->modify('+2 hours')));
        self::assertFalse($both->isDue($this->now()->modify('+2 hours')), 'a sent post is not due again');
    }
}
