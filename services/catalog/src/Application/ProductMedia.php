<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\CatalogError;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Photos and videos are uploaded once, then referenced by URL in the product (one PATCH under `If-Match`). */
final readonly class ProductMedia
{
    public const MAX_PHOTO_BYTES = 10 * 1024 * 1024;
    public const MAX_VIDEO_BYTES = 40 * 1024 * 1024;
    public const MAX_VIDEO_SECONDS = 15;
    private const TOLERANCE = 0.25; // containers round the duration: a clip of "15 s" may be stored as 15.2

    public function __construct(private MediaStore $store, private PhotoNormalizer $photos, private VideoEncoder $videos)
    {
    }

    public function uploadPhoto(Actor $actor, string $data): string
    {
        $actor->require(Permission::CATALOG_WRITE);
        if (strlen($data) > self::MAX_PHOTO_BYTES) {
            throw new CatalogError('photo larger than '.(self::MAX_PHOTO_BYTES >> 20).' MB', 'IMAGE_TOO_LARGE');
        }

        return $this->store->put("products/{$actor->shop()}/".Ids::new().'.jpg', $this->photos->normalize($data), 'image/jpeg');
    }

    /** @return array{string, float} the URL and the length in seconds */
    public function uploadVideo(Actor $actor, string $data): array
    {
        $actor->require(Permission::CATALOG_WRITE);
        if (strlen($data) > self::MAX_VIDEO_BYTES) {
            throw new CatalogError('video larger than '.(self::MAX_VIDEO_BYTES >> 20).' MB', 'VIDEO_TOO_LARGE');
        }
        $seconds = Mp4::duration($data);
        if ($seconds <= 0) {
            throw new CatalogError('this video is empty', 'INVALID_VIDEO');
        }
        if ($seconds > self::MAX_VIDEO_SECONDS + self::TOLERANCE) {
            throw new CatalogError(sprintf('video longer than %d seconds (%.1f s)', self::MAX_VIDEO_SECONDS, $seconds), 'VIDEO_TOO_LONG');
        }
        $url = $this->store->put("products/{$actor->shop()}/".Ids::new().'.mp4', $this->videos->encode($data), 'video/mp4');

        return [$url, round($seconds, 1)];
    }
}
