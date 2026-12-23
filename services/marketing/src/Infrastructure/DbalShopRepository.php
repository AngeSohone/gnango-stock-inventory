<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Marketing\Application\ShopRepository;
use Gnango\Marketing\Domain\ShopProfile;

final readonly class DbalShopRepository implements ShopRepository
{
    private const COLUMNS = 'shop_id, name, currency, features, facebook_catalog_id, whatsapp_catalog_id, tiktok_shop_id, login_verified, whatsapp_group_link, whatsapp_channel_id,
        social_profiles, meta_token_sealed, meta_token_hint, meta_token_expires_at, tiktok_token_sealed, tiktok_token_expires_at, page_id, page_name, instagram_id, instagram_name,
        page_token_sealed, version';

    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId): ?ShopProfile
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM shop_profiles WHERE shop_id = ?', [$shopId]);

        return $row === false ? null : self::hydrate($row);
    }

    public function lock(string $shopId): ShopProfile
    {
        $this->connection->executeStatement('INSERT INTO shop_profiles (shop_id) VALUES (?) ON CONFLICT (shop_id) DO NOTHING', [$shopId]);
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM shop_profiles WHERE shop_id = ? FOR UPDATE', [$shopId]);
        if ($row === false) {
            throw new \LogicException('a shop profile was just created');
        }

        return self::hydrate($row);
    }

    public function save(ShopProfile $shop): void
    {
        try {
            $this->connection->executeStatement(
                'INSERT INTO shop_profiles ('.self::COLUMNS.') VALUES (?, ?, ?, ?::jsonb, ?, ?, ?, ?::jsonb, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (shop_id) DO UPDATE SET name = EXCLUDED.name, currency = EXCLUDED.currency, features = EXCLUDED.features, facebook_catalog_id = EXCLUDED.facebook_catalog_id,
                    whatsapp_catalog_id = EXCLUDED.whatsapp_catalog_id, tiktok_shop_id = EXCLUDED.tiktok_shop_id, login_verified = EXCLUDED.login_verified,
                    whatsapp_group_link = EXCLUDED.whatsapp_group_link, whatsapp_channel_id = EXCLUDED.whatsapp_channel_id, social_profiles = EXCLUDED.social_profiles,
                    meta_token_sealed = EXCLUDED.meta_token_sealed, meta_token_hint = EXCLUDED.meta_token_hint, meta_token_expires_at = EXCLUDED.meta_token_expires_at,
                    tiktok_token_sealed = EXCLUDED.tiktok_token_sealed, tiktok_token_expires_at = EXCLUDED.tiktok_token_expires_at, page_id = EXCLUDED.page_id,
                    page_name = EXCLUDED.page_name, instagram_id = EXCLUDED.instagram_id, instagram_name = EXCLUDED.instagram_name,
                    page_token_sealed = EXCLUDED.page_token_sealed, version = EXCLUDED.version',
                [
                    $shop->shopId, $shop->name, $shop->currency, Rows::json($shop->features), $shop->facebookCatalogId, $shop->whatsappCatalogId, $shop->tiktokShopId,
                    Rows::json($shop->loginVerified), $shop->whatsappGroupLink, $shop->whatsappChannelId, Rows::json((object) $shop->socialProfiles),
                    $shop->metaTokenSealed, $shop->metaTokenHint, Rows::stamp($shop->metaTokenExpiresAt), $shop->tiktokTokenSealed, Rows::stamp($shop->tiktokTokenExpiresAt),
                    $shop->pageId, $shop->pageName, $shop->instagramId, $shop->instagramName, $shop->pageTokenSealed, $shop->version,
                ],
            );
        } catch (UniqueConstraintViolationException) {
            throw new AlreadyExists('this catalogue or TikTok shop is already linked to another Gnango shop', 'SOCIAL_ACCOUNT_TAKEN');
        }
    }

    public function expiringMetaTokens(\DateTimeImmutable $before): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('SELECT shop_id FROM shop_profiles WHERE meta_token_sealed IS NOT NULL AND meta_token_expires_at IS NOT NULL AND meta_token_expires_at < ? ORDER BY shop_id', [Rows::stamp($before)]));
    }

    public function expiringTiktokTokens(\DateTimeImmutable $before): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('SELECT shop_id FROM shop_profiles WHERE tiktok_token_sealed IS NOT NULL AND tiktok_token_expires_at IS NOT NULL AND tiktok_token_expires_at < ? ORDER BY shop_id', [Rows::stamp($before)]));
    }

    public function holdersOf(array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT shop_id FROM shop_profiles WHERE facebook_catalog_id IN (?) OR whatsapp_catalog_id IN (?) OR tiktok_shop_id IN (?)',
            [$externalIds, $externalIds, $externalIds],
            [ArrayParameterType::STRING, ArrayParameterType::STRING, ArrayParameterType::STRING],
        ));
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): ShopProfile
    {
        $shop = new ShopProfile((string) $row['shop_id']);
        $shop->name = (string) $row['name'];
        $shop->currency = Rows::string($row['currency']) === null ? null : trim((string) $row['currency']);
        $shop->features = Rows::strings($row['features']);
        $shop->facebookCatalogId = Rows::string($row['facebook_catalog_id']);
        $shop->whatsappCatalogId = Rows::string($row['whatsapp_catalog_id']);
        $shop->tiktokShopId = Rows::string($row['tiktok_shop_id']);
        $shop->loginVerified = Rows::strings($row['login_verified']);
        $shop->whatsappGroupLink = Rows::string($row['whatsapp_group_link']);
        $shop->whatsappChannelId = Rows::string($row['whatsapp_channel_id']);
        $profiles = json_decode((string) $row['social_profiles'], true);
        $shop->socialProfiles = is_array($profiles) ? array_map('strval', $profiles) : [];
        $shop->metaTokenSealed = Rows::string($row['meta_token_sealed']);
        $shop->metaTokenHint = Rows::string($row['meta_token_hint']);
        $shop->metaTokenExpiresAt = Rows::optionalTime($row['meta_token_expires_at']);
        $shop->tiktokTokenSealed = Rows::string($row['tiktok_token_sealed']);
        $shop->tiktokTokenExpiresAt = Rows::optionalTime($row['tiktok_token_expires_at']);
        $shop->pageId = Rows::string($row['page_id']);
        $shop->pageName = Rows::string($row['page_name']);
        $shop->instagramId = Rows::string($row['instagram_id']);
        $shop->instagramName = Rows::string($row['instagram_name']);
        $shop->pageTokenSealed = Rows::string($row['page_token_sealed']);
        $shop->version = (int) $row['version'];

        return $shop;
    }
}
