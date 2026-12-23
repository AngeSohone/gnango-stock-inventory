<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

/**
 * What marketing knows of a shop: from account events (name, currency, plan features) and the social accounts its owner
 * (or a platform admin) linked (ids; Gnango's or the owner's own tokens publish, sealed).
 */
final class ShopProfile
{
    /** Meta commerce catalogue ids are numbers (Commerce Manager, catalogue settings). */
    public const CATALOG_ID = '/^\d{1,30}$/';
    public const GROUP_LINK = '#^https://chat\.whatsapp\.com/[A-Za-z0-9]{10,40}(\?[A-Za-z0-9=&_.%-]{0,200})?$#';
    /** A WhatsApp Channel: its numeric id (`120363…@newsletter`), its invite code, or its link. */
    public const CHANNEL_ID = '#^(\d{10,30}(@newsletter)?|[A-Za-z0-9]{10,40}|https://whatsapp\.com/channel/[A-Za-z0-9]{10,40})$#';
    public const TIKTOK_SHOP_ID = '/^[A-Za-z0-9_-]{3,64}$/';
    public const HANDLE = '/^@?[A-Za-z0-9._-]{1,60}$/';

    /** The other networks a shop can list its page for (posts made by hand): network => domains its links may use. */
    public const PROFILE_NETWORKS = [
        'instagram' => ['instagram.com'],
        'facebook_page' => ['facebook.com', 'fb.com'],
        'tiktok' => ['tiktok.com'],
        'youtube' => ['youtube.com', 'youtu.be'],
        'x' => ['x.com', 'twitter.com'],
        'linkedin' => ['linkedin.com'],
        'snapchat' => ['snapchat.com'],
        'pinterest' => ['pinterest.com'],
        'telegram' => ['t.me', 'telegram.me'],
    ];

    public string $name = '';
    public ?string $currency = null;
    /** @var list<string> */
    public array $features = [];
    public ?string $facebookCatalogId = null;
    public ?string $whatsappCatalogId = null;
    public ?string $tiktokShopId = null;
    /** @var list<string> channels whose account the owner proved by signing in; the others were linked by a Gnango admin */
    public array $loginVerified = [];
    public ?string $whatsappGroupLink = null;
    public ?string $whatsappChannelId = null;
    /** @var array<string, string> */
    public array $socialProfiles = [];
    public ?string $metaTokenSealed = null;
    public ?string $metaTokenHint = null;
    public ?\DateTimeImmutable $metaTokenExpiresAt = null;
    public ?string $tiktokTokenSealed = null;
    public ?\DateTimeImmutable $tiktokTokenExpiresAt = null;
    public ?string $pageId = null;
    public ?string $pageName = null;
    public ?string $instagramId = null;
    public ?string $instagramName = null;
    public ?string $pageTokenSealed = null;
    public int $version = 1;

    public function __construct(public readonly string $shopId)
    {
    }

    public function target(Channel $channel): ?string
    {
        return match ($channel) {
            Channel::FACEBOOK => $this->facebookCatalogId,
            Channel::WHATSAPP => $this->whatsappCatalogId,
            Channel::TIKTOK => $this->tiktokShopId,
        };
    }

    public function includes(Channel $channel): bool
    {
        return in_array($channel->feature(), $this->features, true);
    }

    /**
     * Platform admin (support): sets the three ids, the WhatsApp Channel and the other pages. A channel whose id changed is no
     * longer « proved by login ».
     *
     * @param ?array<string, ?string> $socialProfiles
     */
    public function link(?string $facebookCatalogId, ?string $whatsappCatalogId, ?string $tiktokShopId, ?string $whatsappChannelId = null, ?array $socialProfiles = null): void
    {
        $before = [];
        foreach (Channel::cases() as $channel) {
            $before[$channel->value] = $this->target($channel);
        }
        $this->facebookCatalogId = self::externalId($facebookCatalogId, self::CATALOG_ID, 'facebook_catalog_id');
        $this->whatsappCatalogId = self::externalId($whatsappCatalogId, self::CATALOG_ID, 'whatsapp_catalog_id');
        $this->tiktokShopId = self::externalId($tiktokShopId, self::TIKTOK_SHOP_ID, 'tiktok_shop_id');
        $this->whatsappChannelId = self::externalId($whatsappChannelId, self::CHANNEL_ID, 'whatsapp_channel_id');
        $this->socialProfiles = self::cleanProfiles($socialProfiles ?? []);
        $this->loginVerified = array_values(array_filter($this->loginVerified, fn (string $c): bool => ($before[$c] ?? null) === $this->target(Channel::from($c))));
    }

    public function setMetaToken(?string $sealed, ?string $hint, ?\DateTimeImmutable $expiresAt = null): void
    {
        [$this->metaTokenSealed, $this->metaTokenHint] = $sealed !== null && $sealed !== '' ? [$sealed, $hint] : [null, null];
        $this->metaTokenExpiresAt = $this->metaTokenSealed !== null ? $expiresAt : null;
    }

    public function metaTokenUsable(\DateTimeImmutable $now): bool
    {
        return $this->metaTokenSealed !== null && ($this->metaTokenExpiresAt === null || $this->metaTokenExpiresAt > $now);
    }

    public function setTiktokToken(?string $sealed, ?\DateTimeImmutable $expiresAt = null): void
    {
        $this->tiktokTokenSealed = $sealed !== null && $sealed !== '' ? $sealed : null;
        $this->tiktokTokenExpiresAt = $this->tiktokTokenSealed !== null ? $expiresAt : null;
    }

    public function tiktokTokenUsable(\DateTimeImmutable $now): bool
    {
        return $this->tiktokTokenSealed !== null && ($this->tiktokTokenExpiresAt === null || $this->tiktokTokenExpiresAt > $now);
    }

    /** The shop's own network token needed to publish on this channel is on file. */
    public function hasTokenFor(Channel $channel): bool
    {
        return $channel === Channel::TIKTOK ? $this->tiktokTokenSealed !== null : $this->metaTokenSealed !== null;
    }

    public function connectPage(string $pageId, string $pageName, string $sealedToken, ?string $instagramId = null, ?string $instagramName = null): void
    {
        [$this->pageId, $this->pageName, $this->pageTokenSealed] = [$pageId, mb_substr($pageName, 0, 200), $sealedToken];
        [$this->instagramId, $this->instagramName] = [$instagramId, ($instagramName ?? '') === '' ? null : mb_substr($instagramName, 0, 200)];
    }

    public function disconnectPage(): void
    {
        $this->pageId = $this->pageName = $this->instagramId = $this->instagramName = $this->pageTokenSealed = null;
    }

    /** @return list<string> the networks the owner can post on and read comments from */
    public function networksConnected(): array
    {
        $found = [];
        if ($this->pageId !== null && $this->pageTokenSealed !== null) {
            $found[] = 'facebook';
            if ($this->instagramId !== null) {
                $found[] = 'instagram';
            }
        }

        return $found;
    }

    /** The owner signed in to the network and chose this account: it is proved, not typed. */
    public function attach(Channel $channel, string $externalId): void
    {
        [$pattern, $field] = self::idRule($channel);
        $cleaned = self::externalId($externalId, $pattern, $field);
        match ($channel) {
            Channel::FACEBOOK => $this->facebookCatalogId = $cleaned,
            Channel::WHATSAPP => $this->whatsappCatalogId = $cleaned,
            Channel::TIKTOK => $this->tiktokShopId = $cleaned,
        };
        $this->loginVerified = array_values(array_unique([...$this->loginVerified, $channel->value]));
    }

    public function detach(Channel $channel): void
    {
        match ($channel) {
            Channel::FACEBOOK => $this->facebookCatalogId = null,
            Channel::WHATSAPP => $this->whatsappCatalogId = null,
            Channel::TIKTOK => $this->tiktokShopId = null,
        };
        $this->loginVerified = array_values(array_filter($this->loginVerified, static fn (string $c): bool => $c !== $channel->value));
        if ($this->facebookCatalogId === null && $this->whatsappCatalogId === null) {
            $this->setMetaToken(null, null); // nothing left to publish to: the token goes too
        }
        if ($channel === Channel::TIKTOK) {
            $this->setTiktokToken(null);
        }
    }

    public function setWhatsappGroup(?string $link): void
    {
        $cleaned = trim((string) $link);
        if ($cleaned !== '' && preg_match(self::GROUP_LINK, $cleaned) !== 1) {
            throw MarketingError::invalidAccount('the link must be a WhatsApp group invite (https://chat.whatsapp.com/...)', 'whatsapp_group_link');
        }
        $this->whatsappGroupLink = $cleaned === '' ? null : $cleaned;
    }

    /** @return list<string> */
    public function linkedIds(): array
    {
        return array_values(array_filter([$this->facebookCatalogId, $this->whatsappCatalogId, $this->tiktokShopId], static fn (?string $v): bool => $v !== null));
    }

    /** @return array{string, string} the pattern an account id of the channel must match, and its field name */
    private static function idRule(Channel $channel): array
    {
        return match ($channel) {
            Channel::FACEBOOK => [self::CATALOG_ID, 'facebook_catalog_id'],
            Channel::WHATSAPP => [self::CATALOG_ID, 'whatsapp_catalog_id'],
            Channel::TIKTOK => [self::TIKTOK_SHOP_ID, 'tiktok_shop_id'],
        };
    }

    private static function externalId(?string $value, string $pattern, string $field): ?string
    {
        $cleaned = trim((string) $value);
        if ($cleaned === '') {
            return null;
        }
        if (preg_match($pattern, $cleaned) !== 1) {
            throw MarketingError::invalidAccount("{$field} is not a valid id", $field);
        }

        return $cleaned;
    }

    /**
     * Keeps the pages that are filled in: a known network and an @handle or a link on that network.
     *
     * @param array<string, ?string> $profiles
     *
     * @return array<string, string>
     */
    public static function cleanProfiles(array $profiles): array
    {
        $cleaned = [];
        foreach ($profiles as $network => $raw) {
            $value = trim((string) $raw);
            if (!isset(self::PROFILE_NETWORKS[$network])) {
                throw MarketingError::invalidAccount("{$network} is not a supported network", (string) $network);
            }
            if ($value === '') {
                continue;
            }
            if (preg_match(self::HANDLE, $value) !== 1) {
                $host = strtolower((string) parse_url($value, \PHP_URL_HOST));
                $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
                $ok = parse_url($value, \PHP_URL_SCHEME) === 'https' && mb_strlen($value) <= 200;
                $ok = $ok && array_filter(self::PROFILE_NETWORKS[$network], static fn (string $d): bool => $host === $d || str_ends_with($host, '.'.$d)) !== [];
                if (!$ok) {
                    throw MarketingError::invalidAccount("{$network}: give an @handle or a https link on ".self::PROFILE_NETWORKS[$network][0], (string) $network);
                }
            }
            $cleaned[(string) $network] = $value;
        }

        return $cleaned;
    }
}
