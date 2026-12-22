<?php

declare(strict_types=1);

namespace Gnango\Catalog\Interfaces\Api;

use Gnango\Catalog\Application\MediaStore;
use Gnango\Catalog\Application\ProductMedia;
use Gnango\Catalog\Application\Products;
use Gnango\Catalog\Domain\CatalogError;
use Gnango\Catalog\Infrastructure\LocalMediaStore;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** Upload of photos and videos (raw body), QR images for labels, and the public files themselves. */
#[AsController]
final readonly class MediaController
{
    private const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    private const VIDEO_TYPES = ['video/mp4', 'video/quicktime'];
    private const QR_TYPES = ['svg' => 'image/svg+xml', 'png' => 'image/png'];

    public function __construct(
        private GatewayActorResolver $actors,
        private ProductMedia $media,
        private Products $products,
        private MediaStore $store,
    ) {
    }

    #[Route('/api/v1/products/photos', methods: ['POST'])]
    public function photo(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $this->contentType($request, self::PHOTO_TYPES, 'INVALID_IMAGE', 'send a JPEG, PNG or WebP image');
        $this->size($request, ProductMedia::MAX_PHOTO_BYTES, 'IMAGE_TOO_LARGE', 'photo larger than 10 MB');

        return new JsonResponse(['url' => $this->media->uploadPhoto($actor, $request->getContent())], 201);
    }

    #[Route('/api/v1/products/videos', methods: ['POST'])]
    public function video(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $this->contentType($request, self::VIDEO_TYPES, 'INVALID_VIDEO', 'send an MP4 or MOV video');
        $this->size($request, ProductMedia::MAX_VIDEO_BYTES, 'VIDEO_TOO_LARGE', 'video larger than 40 MB');
        [$url, $seconds] = $this->media->uploadVideo($actor, $request->getContent());

        return new JsonResponse(['url' => $url, 'duration_seconds' => $seconds], 201);
    }

    #[Route('/api/v1/products/{id}/variants/{variantId}/qrcode', methods: ['GET'])]
    public function qrCode(string $id, string $variantId, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $product = $this->products->get($actor, $id);
        $variant = $product->variant($variantId);
        $format = (string) $request->query->get('format', 'svg');
        if (!isset(self::QR_TYPES[$format])) {
            throw new InvalidValue('format is svg or png', 'format');
        }
        $scale = (string) $request->query->get('scale', '8');
        if (preg_match('/^\d{1,2}$/', $scale) !== 1 || (int) $scale < 1 || (int) $scale > 40) {
            throw new InvalidValue('scale is 1 to 40 pixels per module', 'scale');
        }
        $content = $variant->qrCode !== null ? $variant->qrCode->value : $variant->sku->value;
        $etag = Conditional::weak([$product->id, $product->version(), $variantId, $content, $format, $scale]);
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, max-age=3600'];
        if (Conditional::matches($request, $etag)) {
            return new Response('', 304, $headers);
        }
        $image = $format === 'svg' ? QrImage::svg($content, (int) $scale) : QrImage::png($content, (int) $scale);

        return new Response($image, 200, $headers + ['Content-Type' => self::QR_TYPES[$format]]);
    }

    /** Public: the keys are unguessable and unique per upload, so the file never changes. */
    #[Route('/media/{key}', requirements: ['key' => '.+'], methods: ['GET'])]
    public function file(string $key): Response
    {
        $headers = ['Cache-Control' => 'public, max-age=31536000, immutable'];
        $type = str_ends_with($key, '.mp4') ? 'video/mp4' : 'image/jpeg';
        $path = $this->store->path($key);
        if ($path !== null) {
            // a file on disk: answers Range requests (partial content), which videos need
            $response = new BinaryFileResponse($path, 200, $headers + ['Content-Type' => $type]);
            $response->headers->set('Content-Type', $type);

            return $response;
        }
        $data = preg_match(LocalMediaStore::KEY, $key) === 1 ? $this->store->read($key) : null;
        if ($data === null) {
            throw new NotFound('no such file');
        }

        return new Response($data, 200, $headers + ['Content-Type' => $type]);
    }

    /** @param list<string> $allowed */
    private function contentType(Request $request, array $allowed, string $code, string $message): void
    {
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type', ''))[0]));
        if (!in_array($type, $allowed, true)) {
            throw new CatalogError($message, $code);
        }
    }

    private function size(Request $request, int $max, string $code, string $message): void
    {
        if ((int) $request->headers->get('Content-Length', '0') > $max) {
            throw new CatalogError($message, $code);
        }
    }
}
