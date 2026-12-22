<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests;

use Gnango\Catalog\Application\Mp4;
use Gnango\Catalog\Application\ProductMedia;
use Gnango\Catalog\Infrastructure\InMemoryMediaStore;
use Gnango\Catalog\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Tests\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class MediaApiTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['account.shop.created.v1'](['id' => 'e1', 'data' => ['shop_id' => self::SHOP, 'name' => 'Awa', 'currency' => 'XOF']]);
    }

    /** @param array<string, string> $headers */
    private function raw(string $method, string $uri, string $body, string $type, array $headers = []): Response
    {
        $server = ['CONTENT_TYPE' => $type];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->kernel->handle(Request::create($uri, $method, [], [], [], $server, $body));
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function png(int $width, int $height, bool $transparent = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($transparent) {
            imagealphablending($image, false);
            imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 255, 0, 0, 127));
            imagesavealpha($image, true);
        } else {
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 10, 120, 200));
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** A minimal MP4: `ftyp` and `moov/mvhd` with a timescale of 1000. */
    private function mp4(float $seconds): string
    {
        $mvhd = "\0\0\0\0".str_repeat("\0", 8).pack('N', 1000).pack('N', (int) ($seconds * 1000)).str_repeat("\0", 80);
        $mvhdBox = pack('N', 8 + strlen($mvhd)).'mvhd'.$mvhd;
        $moov = pack('N', 8 + strlen($mvhdBox)).'moov'.$mvhdBox;
        $ftyp = pack('N', 16).'ftypisom'."\0\0\0\0";

        return $ftyp.$moov;
    }

    private function store(): InMemoryMediaStore
    {
        $store = $this->kernel->getContainer()->get(\Gnango\Catalog\Application\MediaStore::class);
        \assert($store instanceof InMemoryMediaStore);

        return $store;
    }

    public function testAPhotoIsNormalisedToAJpegOfAtMost1600Pixels(): void
    {
        $response = $this->raw('POST', '/api/v1/products/photos', $this->png(3200, 1600), 'image/png', $this->as('owner', self::SHOP));
        self::assertSame(201, $response->getStatusCode());
        $url = $this->json($response)['url'];
        self::assertMatchesRegularExpression('#^http://media\.test/products/'.self::SHOP.'/[0-9a-f-]{36}\.jpg$#', $url);
        $key = substr($url, strlen('http://media.test/'));
        $stored = $this->store()->files[$key];
        $info = getimagesizefromstring($stored);
        self::assertIsArray($info);
        self::assertSame([IMAGETYPE_JPEG, 1600, 800], [$info[2], $info[0], $info[1]]);

        // the public file: no identity needed, cached for good
        $served = $this->raw('GET', '/media/'.$key, '', 'text/plain');
        self::assertSame(200, $served->getStatusCode());
        self::assertSame('image/jpeg', $served->headers->get('Content-Type'));
        self::assertStringContainsString('immutable', (string) $served->headers->get('Cache-Control'));
        self::assertSame($stored, $served->getContent());
    }

    public function testTransparencyIsFlattenedOnWhite(): void
    {
        $response = $this->raw('POST', '/api/v1/products/photos', $this->png(40, 40, true), 'image/png', $this->as('owner', self::SHOP));
        $key = substr($this->json($response)['url'], strlen('http://media.test/'));
        $image = imagecreatefromstring($this->store()->files[$key]);
        self::assertNotFalse($image);
        $pixel = imagecolorat($image, 20, 20);
        self::assertGreaterThan(240, ($pixel >> 16) & 0xFF);
        self::assertGreaterThan(240, ($pixel >> 8) & 0xFF);
    }

    public function testBadPhotosAreRefused(): void
    {
        $owner = $this->as('owner', self::SHOP);
        $wrongType = $this->raw('POST', '/api/v1/products/photos', 'x', 'text/plain', $owner);
        self::assertSame([422, 'INVALID_IMAGE'], [$wrongType->getStatusCode(), $this->json($wrongType)['code']]);
        $garbage = $this->raw('POST', '/api/v1/products/photos', 'not an image', 'image/png', $owner);
        self::assertSame([422, 'INVALID_IMAGE'], [$garbage->getStatusCode(), $this->json($garbage)['code']]);
        $vendor = $this->raw('POST', '/api/v1/products/photos', $this->png(10, 10), 'image/png', $this->as('vendor', self::SHOP));
        self::assertSame(403, $vendor->getStatusCode());
        $tooBig = $this->raw('POST', '/api/v1/products/photos', 'x', 'image/png', $owner + ['Content-Length' => (string) (ProductMedia::MAX_PHOTO_BYTES + 1)]);
        self::assertSame('IMAGE_TOO_LARGE', $this->json($tooBig)['code']);
    }

    public function testAShortVideoIsStoredWithItsLength(): void
    {
        $response = $this->raw('POST', '/api/v1/products/videos', $this->mp4(12.4), 'video/mp4', $this->as('owner', self::SHOP));
        self::assertSame(201, $response->getStatusCode());
        $body = $this->json($response);
        self::assertSame(12.4, $body['duration_seconds']);
        self::assertStringEndsWith('.mp4', $body['url']);
        self::assertCount(1, $this->store()->files);
    }

    public function testAVideoThatIsTooLongOrNotAVideoIsRefused(): void
    {
        $owner = $this->as('owner', self::SHOP);
        $long = $this->raw('POST', '/api/v1/products/videos', $this->mp4(20), 'video/mp4', $owner);
        self::assertSame([422, 'VIDEO_TOO_LONG'], [$long->getStatusCode(), $this->json($long)['code']]);
        $tolerated = $this->raw('POST', '/api/v1/products/videos', $this->mp4(15.2), 'video/mp4', $owner);
        self::assertSame(201, $tolerated->getStatusCode());
        $junk = $this->raw('POST', '/api/v1/products/videos', 'not a video at all', 'video/mp4', $owner);
        self::assertSame('INVALID_VIDEO', $this->json($junk)['code']);
        $type = $this->raw('POST', '/api/v1/products/videos', $this->mp4(5), 'image/png', $owner);
        self::assertSame('INVALID_VIDEO', $this->json($type)['code']);
    }

    public function testTheLengthIsReadFromTheMvhdBox(): void
    {
        self::assertEqualsWithDelta(7.5, Mp4::duration($this->mp4(7.5)), 0.001);
    }

    public function testUnknownMediaKeysAre404(): void
    {
        self::assertSame(404, $this->raw('GET', '/media/products/x/y.jpg', '', 'text/plain')->getStatusCode());
        self::assertSame(404, $this->raw('GET', '/media/../../etc/passwd', '', 'text/plain')->getStatusCode());
    }

    public function testQrCodeImagesForLabels(): void
    {
        [, $product] = $this->call('POST', '/api/v1/products', ['name' => 'Wax', 'variants' => [
            ['sku' => 'WAX-1', 'prices' => [['amount' => 100, 'currency' => 'XOF']]],
            ['sku' => 'WAX-2', 'qr_code' => 'https://gnango.example/p/2', 'prices' => [['amount' => 100, 'currency' => 'XOF']]],
        ]], $this->as('owner', self::SHOP));
        $base = '/api/v1/products/'.$product['id'].'/variants/';
        $owner = $this->as('vendor', self::SHOP);

        $svg = $this->raw('GET', $base.$product['variants'][0]['id'].'/qrcode', '', 'text/plain', $owner);
        self::assertSame([200, 'image/svg+xml'], [$svg->getStatusCode(), $svg->headers->get('Content-Type')]);
        self::assertStringStartsWith('<svg', (string) $svg->getContent());

        $png = $this->raw('GET', $base.$product['variants'][0]['id'].'/qrcode?format=png&scale=4', '', 'text/plain', $owner);
        self::assertSame('image/png', $png->headers->get('Content-Type'));
        self::assertStringStartsWith("\x89PNG", (string) $png->getContent());
        $size = getimagesizefromstring((string) $png->getContent());
        self::assertIsArray($size);
        self::assertSame(0, $size[0] % 4, 'a whole number of pixels per module');

        // the QR content wins over the reference, so the two variants differ
        $other = $this->raw('GET', $base.$product['variants'][1]['id'].'/qrcode', '', 'text/plain', $owner);
        self::assertNotSame($svg->getContent(), $other->getContent());

        $etag = (string) $svg->headers->get('ETag');
        $again = $this->raw('GET', $base.$product['variants'][0]['id'].'/qrcode', '', 'text/plain', $owner + ['If-None-Match' => $etag]);
        self::assertSame(304, $again->getStatusCode());

        foreach (['format=gif', 'scale=0', 'scale=41', 'scale=abc'] as $bad) {
            self::assertSame(422, $this->raw('GET', $base.$product['variants'][0]['id'].'/qrcode?'.$bad, '', 'text/plain', $owner)->getStatusCode(), $bad);
        }
        self::assertSame(404, $this->raw('GET', $base.'0192e3a0-0000-7000-8000-0000000000ff/qrcode', '', 'text/plain', $owner)->getStatusCode());
    }
}
