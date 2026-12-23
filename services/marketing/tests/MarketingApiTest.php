<?php

declare(strict_types=1);

namespace Gnango\Marketing\Tests;

use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Tests\ApiTestCase;
use Gnango\Marketing\Application\ShopRepository;
use Gnango\Marketing\Infrastructure\SandboxPageClient;
use Gnango\Marketing\Infrastructure\SandboxPublisher;
use Gnango\Marketing\Kernel;

final class MarketingApiTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const OTHER = '0192e3a0-0000-7000-8000-0000000000a2';
    private const PRODUCT = '0192e3a0-0000-7000-8000-0000000000d1';
    private const BARE = '0192e3a0-0000-7000-8000-0000000000d2';
    private const VARIANT = '0192e3a0-0000-7000-8000-0000000000b1';
    private const VARIANT2 = '0192e3a0-0000-7000-8000-0000000000b2';
    private const BARE_VARIANT = '0192e3a0-0000-7000-8000-0000000000b3';
    private const SUPPLY = '0192e3a0-0000-7000-8000-0000000000c1';
    private const ADMIN_USER = '0192e3a0-0000-7000-8000-0000000000ee';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @param array<string, mixed> $envelope */
    private function deliver(string $type, string $shop, array $envelope): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers[$type](['id' => 'evt-'.bin2hex(random_bytes(4)), 'type' => $type, 'source' => 'test', 'shopid' => $shop] + $envelope);
    }

    private function shop(string $shop = self::SHOP, string $name = 'Boutique Awa'): void
    {
        $this->deliver('account.shop.created.v1', $shop, ['data' => ['shop_id' => $shop, 'name' => $name, 'currency' => 'XOF']]);
        $this->deliver('account.subscription.changed.v1', $shop, ['data' => ['shop_id' => $shop, 'features' => ['social.facebook', 'social.tiktok']]]);
    }

    private function product(string $id = self::PRODUCT, string $variant = self::VARIANT, int $version = 1, bool $priced = true, bool $withImage = true, string $shop = self::SHOP): void
    {
        $this->deliver('catalog.product.updated.v1', $shop, ['subject' => $id, 'aggregateversion' => $version, 'data' => [
            'product_id' => $id, 'shop_id' => $shop, 'name' => 'Pagne wax', 'brand' => 'Awa', 'active' => true,
            'images' => $withImage ? ['https://cdn.example/pagne.jpg', 'https://cdn.example/pagne2.jpg'] : [],
            'variants' => [['variant_id' => $variant, 'sku' => 'WAX-'.substr($variant, -2), 'attributes' => ['Bleu'], 'title' => '', 'active' => true, 'prices' => $priced ? [['amount' => 15000, 'currency' => 'XOF']] : []]],
        ]]);
    }

    private function received(string $variant = self::VARIANT, int $quantity = 10, string $supply = self::SUPPLY): void
    {
        $this->deliver('inventory.supply.received.v1', self::SHOP, ['subject' => $supply, 'data' => ['lines' => [['variant_id' => $variant, 'label' => 'Pagne', 'quantity' => $quantity]]]]);
    }

    private function admin(): void
    {
        [$status] = $this->call('PUT', '/api/v1/admin/shops/'.self::SHOP.'/channels', ['facebook_catalog_id' => '1234567890', 'tiktok_shop_id' => '7495-awa_ci'], $this->as('admin', null, self::ADMIN_USER));
        self::assertSame(200, $status);
    }

    private function campaign(): string
    {
        [$status, $list] = $this->call('GET', '/api/v1/campaigns?supply_id='.self::SUPPLY, null, $this->as('owner', self::SHOP));
        self::assertSame(200, $status);
        self::assertCount(1, $list['items']);

        return $list['items'][0]['id'];
    }

    public function testAReceivedSupplyDraftsACampaignWithWhatPostsShow(): void
    {
        $this->shop();
        $this->product();
        $this->received();
        $this->received(quantity: 5);

        $id = $this->campaign();
        [$status, $campaign] = $this->call('GET', '/api/v1/campaigns/'.$id, null, $this->as('vendor', self::SHOP));
        self::assertSame(200, $status);
        self::assertSame('draft', $campaign['status']);
        self::assertSame(15, $campaign['items'][0]['quantity'], 'a second reception of the same supply adds up');
        self::assertSame('Pagne wax Bleu', $campaign['items'][0]['title']);
        self::assertSame([], $campaign['items'][0]['problems']);
        self::assertSame(['amount' => 15000, 'currency' => 'XOF'], $campaign['items'][0]['price']);
        $link = $campaign['links'][self::VARIANT];
        self::assertSame('http://localhost:5173/p/'.self::SHOP.'/'.self::PRODUCT.'?v='.self::VARIANT."&c={$id}", $link);
        self::assertSame($link, $campaign['listings'][self::VARIANT]['link']);
        self::assertSame('"2"', $this->responseHeaders['etag'], 'the second reception saved the campaign once more');
        self::assertSame('marketing.campaign.drafted.v1', $this->events()->published()[0]->type());
    }

    public function testAProductWithoutPriceOrPhotoIsReportedNotSent(): void
    {
        $this->shop();
        $this->product(self::BARE, self::BARE_VARIANT, priced: false, withImage: false);
        $this->received(self::BARE_VARIANT);
        $this->admin();

        $id = $this->campaign();
        [, $campaign] = $this->call('GET', '/api/v1/campaigns/'.$id, null, $this->as('owner', self::SHOP));
        self::assertSame(['no_price', 'no_image'], $campaign['items'][0]['problems']);
        [$status, $error] = $this->call('POST', "/api/v1/campaigns/{$id}/publish", ['channels' => ['facebook']], $this->as('owner', self::SHOP) + ['If-Match' => '"1"']);
        self::assertSame([422, 'NOTHING_TO_PUBLISH'], [$status, $error['code']]);
    }

    public function testTheOwnerPublishesOnALinkedChannelAndPublishingAgainUpdates(): void
    {
        $this->shop();
        $this->product();
        $this->received();
        $this->admin();
        $id = $this->campaign();
        $owner = $this->as('owner', self::SHOP);

        [$status, $done] = $this->call('POST', "/api/v1/campaigns/{$id}/publish", ['channels' => ['facebook']], $owner + ['If-Match' => '"1"']);
        self::assertSame(200, $status);
        self::assertSame('published', $done['status']);
        self::assertSame(2, $done['version']);
        self::assertSame(['channel' => 'facebook', 'published' => 1, 'failed' => [], 'sandbox' => true], array_diff_key($done['publications'][0], ['published_at' => 1]));
        $event = $this->events()->published()[1];
        self::assertSame('marketing.campaign.published.v1', $event->type());
        self::assertSame(['facebook', [self::VARIANT]], [$event->data()['channel'], $event->data()['published']]);

        $publisher = $this->kernel->getContainer()->get(SandboxPublisher::class);
        self::assertSame('1234567890', $publisher->sent[0][1]);
        self::assertNull($publisher->sent[0][2][0]->knownId);

        [$stale] = $this->call('POST', "/api/v1/campaigns/{$id}/publish", ['channels' => ['facebook']], $owner + ['If-Match' => '"1"']);
        self::assertSame(409, $stale);
        [$again] = $this->call('POST', "/api/v1/campaigns/{$id}/publish", ['channels' => ['facebook']], $owner + ['If-Match' => '"2"']);
        self::assertSame(200, $again);
        self::assertSame('sandbox-facebook-'.substr(self::VARIANT, -8), $publisher->sent[1][2][0]->knownId, 'the second publication updates the item of the first');
        [$missing] = $this->call('POST', "/api/v1/campaigns/{$id}/publish", ['channels' => ['facebook']], $owner);
        self::assertSame(428, $missing);
    }

    public function testRefusalsAreExplicit(): void
    {
        $this->shop();
        $this->product();
        $this->received();
        $id = $this->campaign();
        $owner = $this->as('owner', self::SHOP) + ['If-Match' => '"1"'];

        [$status, $error] = $this->call('POST', "/api/v1/campaigns/{$id}/publish", ['channels' => ['whatsapp']], $owner);
        self::assertSame([422, 'CHANNEL_NOT_INCLUDED'], [$status, $error['code']]);
        [$status, $error] = $this->call('POST', "/api/v1/campaigns/{$id}/publish", ['channels' => ['facebook']], $owner);
        self::assertSame([422, 'CHANNEL_NOT_LINKED'], [$status, $error['code']]);
        [$status] = $this->call('POST', "/api/v1/campaigns/{$id}/publish", ['channels' => ['facebook']], $this->as('vendor', self::SHOP) + ['If-Match' => '"1"']);
        self::assertSame(403, $status);
        [$status] = $this->call('POST', "/api/v1/campaigns/{$id}/publish", ['channels' => []], $owner);
        self::assertSame(422, $status);
        [$status] = $this->call('GET', "/api/v1/campaigns/{$id}", null, $this->as('owner', self::OTHER));
        self::assertSame(404, $status, 'another shop cannot read it');
    }

    public function testAProductsOwnCampaignAndTheCatalogueFollowTheProducts(): void
    {
        $this->shop();
        $this->product();
        $owner = $this->as('owner', self::SHOP);

        [$status, $own] = $this->call('POST', '/api/v1/campaigns', ['product_id' => self::PRODUCT], $owner);
        self::assertSame([201, self::PRODUCT, null], [$status, $own['product_id'], $own['items'][0]['quantity']]);
        [, $same] = $this->call('POST', '/api/v1/campaigns', ['product_id' => self::PRODUCT], $owner);
        self::assertSame($own['id'], $same['id'], 'one campaign per product');

        $this->product(self::BARE, self::BARE_VARIANT);
        [, $catalog] = $this->call('POST', '/api/v1/campaigns', ['catalog' => true], $owner);
        self::assertTrue($catalog['catalog']);
        self::assertCount(2, $catalog['items']);
        $this->deliver('catalog.product.archived.v1', self::SHOP, ['subject' => self::BARE, 'aggregateversion' => 2, 'data' => ['shop_id' => self::SHOP, 'variant_ids' => [self::BARE_VARIANT]]]);
        [, $found] = $this->call('GET', '/api/v1/campaigns?catalog=true', null, $owner);
        self::assertCount(1, $found['items'][0]['items'], 'the catalogue campaign follows the catalogue');

        // an update that arrives late does not undo a newer one
        $this->product(version: 5);
        $this->deliver('catalog.product.updated.v1', self::SHOP, ['subject' => self::PRODUCT, 'aggregateversion' => 3, 'data' => ['product_id' => self::PRODUCT, 'shop_id' => self::SHOP, 'name' => 'Vieux nom', 'variants' => []]]);
        [, $own] = $this->call('GET', '/api/v1/campaigns?product_id='.self::PRODUCT, null, $owner);
        self::assertSame('Pagne wax Bleu', $own['items'][0]['items'][0]['title']);

        [$status, $error] = $this->call('POST', '/api/v1/campaigns', ['product_id' => '0192e3a0-0000-7000-8000-0000000000ff'], $owner);
        self::assertSame([404, 'NOT_FOUND'], [$status, $error['code']]);
        [$status] = $this->call('POST', '/api/v1/campaigns', ['catalog' => true, 'product_id' => self::PRODUCT], $owner);
        self::assertSame(422, $status);
    }

    public function testAdminLinksAccountsOnceAndNeverReturnsTheToken(): void
    {
        $this->shop();
        $this->shop(self::OTHER, 'Autre');
        $admin = $this->as('admin', null, self::ADMIN_USER);
        $token = 'EAAB'.str_repeat('x', 40).'a1b2';

        [$status, $out] = $this->call('PUT', '/api/v1/admin/shops/'.self::SHOP.'/channels', [
            'facebook_catalog_id' => '1234567890', 'whatsapp_catalog_id' => '1234567891', 'whatsapp_channel_id' => '120363111111111111@newsletter',
            'social_profiles' => ['instagram' => '@awa.wax', 'tiktok' => 'https://www.tiktok.com/@awa', 'youtube' => ''], 'meta_access_token' => $token,
        ], $admin);
        self::assertSame(200, $status);
        self::assertTrue($out['meta_token_set']);
        self::assertSame('…a1b2', $out['meta_token_hint']);
        self::assertSame(['instagram' => '@awa.wax', 'tiktok' => 'https://www.tiktok.com/@awa'], $out['social_profiles']);
        self::assertStringNotContainsString($token, json_encode($out, JSON_THROW_ON_ERROR));
        self::assertSame(2, $out['version']);
        self::assertSame('"2"', $this->responseHeaders['etag']);

        [$status, $error] = $this->call('PUT', '/api/v1/admin/shops/'.self::OTHER.'/channels', ['facebook_catalog_id' => '1234567890'], $admin);
        self::assertSame([409, 'SOCIAL_ACCOUNT_TAKEN'], [$status, $error['code']]);
        [$status, $error] = $this->call('PUT', '/api/v1/admin/shops/'.self::OTHER.'/channels', ['facebook_catalog_id' => 'not a number'], $admin);
        self::assertSame([422, 'INVALID_SOCIAL_ACCOUNT', 'facebook_catalog_id'], [$status, $error['code'], $error['details']['field'] ?? null]);
        [$status] = $this->call('PUT', '/api/v1/admin/shops/'.self::OTHER.'/channels', ['facebook_catalog_id' => '99'], $this->as('owner', self::OTHER));
        self::assertSame(403, $status, 'only a platform admin links accounts');
        [$status] = $this->call('GET', '/api/v1/admin/shops/'.self::SHOP.'/channels', null, $this->as('owner', self::SHOP));
        self::assertSame(403, $status);
        [$status, $error] = $this->call('PUT', '/api/v1/admin/shops/'.self::OTHER.'/channels', ['meta_access_token' => 'too short'], $admin);
        self::assertSame([422, 'INVALID_SOCIAL_ACCOUNT'], [$status, $error['code']]);

        [, $cleared] = $this->call('PUT', '/api/v1/admin/shops/'.self::SHOP.'/channels', ['facebook_catalog_id' => '1234567890', 'meta_access_token' => ''], $admin);
        self::assertFalse($cleared['meta_token_set']);
        self::assertSame(null, $cleared['whatsapp_catalog_id'], 'a field left out is cleared');
    }

    public function testTheOwnerSignsInChoosesAnAccountAndUnlinksIt(): void
    {
        $this->shop();
        $this->shop(self::OTHER, 'Autre');
        $owner = $this->as('owner', self::SHOP);

        [$status, $start] = $this->call('POST', '/api/v1/shop/social-accounts/connect', ['provider' => 'meta'], $owner);
        self::assertSame(200, $status);
        parse_str((string) parse_url($start['authorize_url'], PHP_URL_QUERY), $query);
        self::assertSame('sandbox', $query['code']);

        [$status, $found] = $this->call('POST', '/api/v1/shop/social-accounts/connect/callback', ['code' => 'sandbox', 'state' => $query['state']], $owner);
        self::assertSame([200, 'meta', '1234567890'], [$status, $found['provider'], $found['options'][0]['id']]);
        self::assertSame(['facebook', 'whatsapp'], $found['options'][0]['channels']);

        [, $before] = $this->call('GET', '/api/v1/shop/social-accounts', null, $owner);
        [$status, $linked] = $this->call('POST', '/api/v1/shop/social-accounts/link', ['ticket' => $found['ticket'], 'account_id' => '1234567890', 'channels' => ['facebook', 'whatsapp']], $owner + ['If-Match' => '"'.$before['version'].'"']);
        self::assertSame(200, $status);
        self::assertSame(['1234567890', '1234567890', ['facebook', 'whatsapp'], 'not_needed', true], [$linked['facebook_catalog_id'], $linked['whatsapp_catalog_id'], $linked['verified_channels'], $linked['sharing'], $linked['meta_token_set']]);
        self::assertNotNull($linked['meta_token_expires_at']);
        $states = array_column($linked['channels'], null, 'channel');
        self::assertTrue($states['facebook']['linked'] && $states['facebook']['available'] && $states['facebook']['sandbox']);
        self::assertFalse($states['whatsapp']['included'], 'the plan decides what is included');

        // the same catalogue cannot be claimed by another shop
        $other = $this->as('owner', self::OTHER);
        [, $startOther] = $this->call('POST', '/api/v1/shop/social-accounts/connect', ['provider' => 'meta'], $other);
        parse_str((string) parse_url($startOther['authorize_url'], PHP_URL_QUERY), $q2);
        [, $foundOther] = $this->call('POST', '/api/v1/shop/social-accounts/connect/callback', ['code' => 'sandbox', 'state' => $q2['state']], $other);
        [, $otherVersion] = $this->call('GET', '/api/v1/shop/social-accounts', null, $other);
        [$status, $taken] = $this->call('POST', '/api/v1/shop/social-accounts/link', ['ticket' => $foundOther['ticket'], 'account_id' => '1234567890', 'channels' => ['facebook']], $other + ['If-Match' => '"'.$otherVersion['version'].'"']);
        self::assertSame([409, 'SOCIAL_ACCOUNT_TAKEN'], [$status, $taken['code']]);

        // a stale version, a ticket of someone else, an account that was not offered
        [$status] = $this->call('POST', '/api/v1/shop/social-accounts/link', ['ticket' => $found['ticket'], 'account_id' => '1234567890', 'channels' => ['facebook']], $owner + ['If-Match' => '"1"']);
        self::assertSame(409, $status);
        [$status, $error] = $this->call('POST', '/api/v1/shop/social-accounts/link', ['ticket' => $found['ticket'], 'account_id' => '1234567890', 'channels' => ['facebook']], $other + ['If-Match' => '"1"']);
        self::assertSame([422, 'SOCIAL_LOGIN_REFUSED'], [$status, $error['code']]);
        [$status, $error] = $this->call('POST', '/api/v1/shop/social-accounts/link', ['ticket' => $found['ticket'], 'account_id' => '555', 'channels' => ['facebook']], $owner + ['If-Match' => '"'.$linked['version'].'"']);
        self::assertSame([422, 'SOCIAL_LOGIN_REFUSED'], [$status, $error['code']]);
        [$status, $error] = $this->call('POST', '/api/v1/shop/social-accounts/link', ['ticket' => $found['ticket'], 'account_id' => '1234567890', 'channels' => ['tiktok']], $owner + ['If-Match' => '"'.$linked['version'].'"']);
        self::assertSame([422, 'SOCIAL_LOGIN_REFUSED'], [$status, $error['code']], 'a catalogue cannot feed TikTok');
        [$status, $error] = $this->call('POST', '/api/v1/shop/social-accounts/connect/callback', ['code' => 'sandbox', 'state' => $q2['state']], $owner);
        self::assertSame([422, 'SOCIAL_LOGIN_REFUSED'], [$status, $error['code']], 'a state issued to someone else');
        [$status, $error] = $this->call('POST', '/api/v1/shop/social-accounts/connect/callback', ['code' => 'wrong', 'state' => $query['state']], $owner);
        self::assertSame([422, 'SOCIAL_LOGIN_REFUSED'], [$status, $error['code']]);

        [$status, $gone] = $this->call('DELETE', '/api/v1/shop/social-accounts/facebook', null, $owner + ['If-Match' => '"'.$linked['version'].'"']);
        self::assertSame(200, $status);
        self::assertSame([null, ['whatsapp']], [$gone['facebook_catalog_id'], $gone['verified_channels']]);
        self::assertTrue($gone['meta_token_set'], 'the WhatsApp catalogue still needs the token');
        [, $none] = $this->call('DELETE', '/api/v1/shop/social-accounts/whatsapp', null, $owner + ['If-Match' => '"'.$gone['version'].'"']);
        self::assertFalse($none['meta_token_set'], 'no catalogue left: the token goes too');
        [$status] = $this->call('DELETE', '/api/v1/shop/social-accounts/myspace', null, $owner + ['If-Match' => '"1"']);
        self::assertSame(422, $status);
        [$status] = $this->call('POST', '/api/v1/shop/social-accounts/connect', ['provider' => 'meta'], $this->as('vendor', self::SHOP));
        self::assertSame(403, $status);
        [$status] = $this->call('POST', '/api/v1/shop/social-accounts/connect', ['provider' => 'myspace'], $owner);
        self::assertSame(422, $status);
    }

    public function testTikTokSignInKeepsNoTokenInTheSandboxAndTheWhatsAppGroupIsValidated(): void
    {
        $this->shop();
        $owner = $this->as('owner', self::SHOP);
        [, $start] = $this->call('POST', '/api/v1/shop/social-accounts/connect', ['provider' => 'tiktok'], $owner);
        parse_str((string) parse_url($start['authorize_url'], PHP_URL_QUERY), $query);
        [, $found] = $this->call('POST', '/api/v1/shop/social-accounts/connect/callback', ['code' => 'sandbox', 'state' => $query['state']], $owner);
        self::assertSame(['7495-awa_ci', '7496-awa_sn'], array_column($found['options'], 'id'));
        [$status, $linked] = $this->call('POST', '/api/v1/shop/social-accounts/link', ['ticket' => $found['ticket'], 'account_id' => '7495-awa_ci', 'channels' => ['tiktok']], $owner + ['If-Match' => '"1"']);
        self::assertSame([200, '7495-awa_ci', ['tiktok'], 'not_needed'], [$status, $linked['tiktok_shop_id'], $linked['verified_channels'], $linked['sharing']]);

        [$status, $group] = $this->call('PUT', '/api/v1/shop/whatsapp-group', ['link' => 'https://chat.whatsapp.com/AbCdEfGhIjKlMn'], $owner);
        self::assertSame([200, 'https://chat.whatsapp.com/AbCdEfGhIjKlMn', $linked['version']], [$status, $group['whatsapp_group_link'], $group['version']]);
        [$status, $error] = $this->call('PUT', '/api/v1/shop/whatsapp-group', ['link' => 'https://example.com/x'], $owner);
        self::assertSame([422, 'INVALID_SOCIAL_ACCOUNT'], [$status, $error['code']]);
        [, $cleared] = $this->call('PUT', '/api/v1/shop/whatsapp-group', ['link' => ''], $owner);
        self::assertNull($cleared['whatsapp_group_link']);
    }

    public function testChannelStatesFollowThePlanAndTheLinks(): void
    {
        $this->shop();
        $this->admin();
        [$status, $states] = $this->call('GET', '/api/v1/shop/channels', null, $this->as('vendor', self::SHOP));
        self::assertSame(200, $status);
        self::assertSame(['facebook', 'whatsapp', 'tiktok'], array_column($states, 'channel'));
        self::assertSame([[true, true, true], [false, false, true], [true, true, true]], array_map(static fn (array $s): array => [$s['included'], $s['linked'], $s['available']], $states));
    }

    private function connectPage(): void
    {
        $owner = $this->as('owner', self::SHOP);
        [, $start] = $this->call('POST', '/api/v1/shop/social-accounts/connect', ['provider' => 'meta_pages'], $owner);
        parse_str((string) parse_url($start['authorize_url'], PHP_URL_QUERY), $query);
        [, $found] = $this->call('POST', '/api/v1/shop/social-accounts/connect/callback', ['code' => 'sandbox', 'state' => $query['state']], $owner);
        [$status, $space] = $this->call('POST', '/api/v1/social/page/link', ['ticket' => $found['ticket'], 'account_id' => 'page-1'], $owner);
        self::assertSame([200, ['facebook', 'instagram'], 'Awa Wax (sandbox)'], [$status, $space['connected'], $space['page_name']]);
    }

    public function testThePostsSpacePublishesNowAndKeepsDraftsAndSchedules(): void
    {
        $this->shop();
        $owner = $this->as('owner', self::SHOP);
        [, $space] = $this->call('GET', '/api/v1/social/space', null, $owner);
        self::assertSame([], $space['connected']);
        [$status, $error] = $this->call('POST', '/api/v1/social/posts', ['text' => 'Arrivage', 'networks' => ['facebook'], 'publish_now' => true], $owner);
        self::assertSame([422, 'PAGE_NOT_CONNECTED'], [$status, $error['code']]);

        $this->connectPage();
        [$status, $draft] = $this->call('POST', '/api/v1/social/posts', ['text' => 'Brouillon', 'networks' => ['facebook']], $owner);
        self::assertSame([201, 'draft'], [$status, $draft['status']]);
        [$status, $post] = $this->call('POST', '/api/v1/social/posts', ['text' => 'Arrivage de wax', 'images' => ['https://cdn.example/a.jpg'], 'networks' => ['facebook', 'instagram'], 'link' => 'https://gnango.example/p/x', 'publish_now' => true], $owner);
        self::assertSame([201, 'published'], [$status, $post['status']]);
        self::assertSame(['facebook', 'instagram'], array_column($post['results'], 'network'));
        $client = $this->kernel->getContainer()->get(SandboxPageClient::class);
        self::assertSame("Arrivage de wax\n\nhttps://gnango.example/p/x", $client->published[0]->caption());

        $future = (new \DateTimeImmutable('+2 days'))->format(DATE_ATOM);
        [$status, $scheduled] = $this->call('PUT', '/api/v1/social/posts/'.$draft['id'], ['text' => 'Pour plus tard', 'networks' => ['facebook'], 'scheduled_at' => $future], $owner);
        self::assertSame([200, 'scheduled'], [$status, $scheduled['status']]);
        [$status] = $this->call('PUT', '/api/v1/social/posts/'.$post['id'], ['text' => 'Trop tard', 'networks' => ['facebook']], $owner);
        self::assertSame(422, $status, 'a published post is not edited here');
        [$status, $error] = $this->call('DELETE', '/api/v1/social/posts/'.$post['id'], null, $owner);
        self::assertSame([422, 'POST_NOT_EDITABLE'], [$status, $error['code']]);

        [, $list] = $this->call('GET', '/api/v1/social/posts', null, $owner);
        self::assertSame([$post['id'], $draft['id']], array_column($list, 'id'), 'newest first');
        [$status] = $this->call('DELETE', '/api/v1/social/posts/'.$draft['id'], null, $owner);
        self::assertSame(204, $status);
        [$status] = $this->call('DELETE', '/api/v1/social/posts/'.$draft['id'], null, $owner);
        self::assertSame(404, $status);

        foreach ([['text' => 'x', 'networks' => []], ['text' => '', 'networks' => ['facebook']], ['text' => 'x', 'networks' => ['instagram']], ['text' => 'x', 'networks' => ['facebook'], 'scheduled_at' => '2020-01-01T00:00:00Z'], ['text' => 'x', 'networks' => ['facebook'], 'images' => ['http://insecure.example/a.jpg']]] as $bad) {
            [$status] = $this->call('POST', '/api/v1/social/posts', $bad, $owner);
            self::assertSame(422, $status, json_encode($bad, JSON_THROW_ON_ERROR));
        }
        [$status] = $this->call('POST', '/api/v1/social/posts', ['text' => 'x', 'networks' => ['facebook']], $this->as('vendor', self::SHOP));
        self::assertSame(403, $status);
    }

    public function testCommentsAreReadAndAnswered(): void
    {
        $this->shop();
        $owner = $this->as('owner', self::SHOP);
        [, $none] = $this->call('GET', '/api/v1/social/comments', null, $owner);
        self::assertSame([], $none);
        $this->connectPage();

        [$status, $comments] = $this->call('GET', '/api/v1/social/comments', null, $owner);
        self::assertSame(200, $status);
        self::assertCount(4, $comments);
        self::assertSame('Awa Diop', $comments[0]['author']);
        [$status] = $this->call('POST', '/api/v1/social/comments/reply', ['network' => 'facebook', 'comment_id' => 'c-fb-1', 'text' => 'Oui, en M !'], $owner);
        self::assertSame(204, $status);
        [, $after] = $this->call('GET', '/api/v1/social/comments', null, $owner);
        self::assertSame([true, ['Oui, en M !']], [$after[0]['replied'], $after[0]['replies']]);
        [$status] = $this->call('POST', '/api/v1/social/comments/reply', ['network' => 'facebook', 'comment_id' => 'bad id!', 'text' => 'x'], $owner);
        self::assertSame(422, $status);

        [$status, $space] = $this->call('DELETE', '/api/v1/social/page', null, $owner);
        self::assertSame([200, []], [$status, $space['connected']]);
        [$status, $error] = $this->call('POST', '/api/v1/social/comments/reply', ['network' => 'facebook', 'comment_id' => 'c-fb-1', 'text' => 'x'], $owner);
        self::assertSame([422, 'PAGE_NOT_CONNECTED'], [$status, $error['code']]);
    }

    public function testFeaturesAreNotLostWhenTheNameChanges(): void
    {
        $this->shop();
        $this->deliver('account.shop.updated.v1', self::SHOP, ['data' => ['shop_id' => self::SHOP, 'name' => 'Nouveau nom', 'currency' => 'XOF']]);
        $this->admin();
        [, $states] = $this->call('GET', '/api/v1/shop/channels', null, $this->as('owner', self::SHOP));
        self::assertTrue($states[0]['included']);
        self::assertSame('Nouveau nom', $this->kernel->getContainer()->get(ShopRepository::class)->get(self::SHOP)?->name);
    }
}
