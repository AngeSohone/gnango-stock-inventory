<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Clock\Clock;
use Gnango\Marketing\Application\ChannelUnavailable;
use Gnango\Marketing\Application\PageClient;
use Gnango\Marketing\Domain\Comment;
use Gnango\Marketing\Domain\NetworkResult;
use Gnango\Marketing\Domain\ShopProfile;
use Gnango\Marketing\Domain\SocialPost;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The owner's own Facebook Page and Instagram account through the Graph API, with the Page's access token (from their sign-in):
 * publish a post (text, photos, link), read the comments under the latest posts, reply.
 */
final readonly class MetaPageClient implements PageClient
{
    public const POSTS_READ = 10; // latest posts whose comments are read
    public const COMMENTS_PER_POST = 25;

    public function __construct(private HttpClientInterface $client, private Clock $clock, private string $version = 'v21.0')
    {
    }

    public function publish(ShopProfile $shop, string $token, SocialPost $post): array
    {
        $out = [];
        foreach ($post->networks as $network) {
            try {
                if ($network === 'facebook') {
                    $out[] = $this->facebook($shop, $token, $post);
                } elseif ($network === 'instagram') {
                    $out[] = $this->instagram($shop, $token, $post);
                }
            } catch (PageRefused $e) {
                $out[] = new NetworkResult($network, error: $e->getMessage());
            }
        }

        return $out;
    }

    public function comments(ShopProfile $shop, string $token, array $networks, int $limit): array
    {
        $found = [];
        if (in_array('facebook', $networks, true) && $shop->pageId !== null) {
            array_push($found, ...$this->facebookComments($shop, $token));
        }
        if (in_array('instagram', $networks, true) && $shop->instagramId !== null) {
            array_push($found, ...$this->instagramComments($shop, $token));
        }
        usort($found, static fn (Comment $a, Comment $b): int => $b->createdAt <=> $a->createdAt);

        return array_slice($found, 0, $limit);
    }

    public function reply(ShopProfile $shop, string $token, string $network, string $commentId, string $text): string
    {
        $edge = $network === 'facebook' ? 'comments' : 'replies';
        try {
            return (string) ($this->call('POST', "{$commentId}/{$edge}", $token, ['message' => $text])['id'] ?? '');
        } catch (PageRefused $e) {
            throw new ChannelUnavailable($e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<mixed>
     */
    private function call(string $method, string $path, string $token, array $fields = []): array
    {
        $url = "https://graph.facebook.com/{$this->version}/{$path}";
        $fields['access_token'] = $token;
        [$status, $body] = Http::send($this->client, $method, $url, $method === 'GET' ? ['query' => $fields] : ['body' => $fields], 'Meta');
        if ($status >= 400 || isset($body['error'])) {
            $error = is_array($body['error'] ?? null) ? $body['error'] : [];
            if (($error['code'] ?? null) === 190) { // the Page token was revoked or expired
                throw new ChannelUnavailable('the Facebook connection expired: the owner reconnects');
            }
            throw new PageRefused(mb_substr((string) ($error['message'] ?? "HTTP {$status}"), 0, 200));
        }

        return $body;
    }

    private function facebook(ShopProfile $shop, string $token, SocialPost $post): NetworkResult
    {
        $page = $shop->pageId ?? '';
        if ($post->images === []) {
            $fields = ['message' => $post->text];
            if ($post->link !== null) {
                $fields['link'] = $post->link;
            }
            $made = $this->call('POST', "{$page}/feed", $token, $fields);
        } elseif (count($post->images) === 1) {
            $made = $this->call('POST', "{$page}/photos", $token, ['url' => $post->images[0], 'caption' => $post->caption()]);
        } else {
            $fields = ['message' => $post->caption()];
            foreach ($post->images as $n => $url) {
                $uploaded = $this->call('POST', "{$page}/photos", $token, ['url' => $url, 'published' => 'false']);
                $fields["attached_media[{$n}]"] = json_encode(['media_fbid' => $uploaded['id'] ?? ''], \JSON_THROW_ON_ERROR);
            }
            $made = $this->call('POST', "{$page}/feed", $token, $fields);
        }
        $id = (string) ($made['post_id'] ?? $made['id'] ?? '');

        return new NetworkResult('facebook', $id, $id !== '' ? "https://www.facebook.com/{$id}" : null);
    }

    private function instagram(ShopProfile $shop, string $token, SocialPost $post): NetworkResult
    {
        $account = $shop->instagramId ?? '';
        if (count($post->images) === 1) {
            $container = $this->call('POST', "{$account}/media", $token, ['image_url' => $post->images[0], 'caption' => $post->caption()]);
        } else {
            $children = [];
            foreach ($post->images as $url) {
                $children[] = (string) ($this->call('POST', "{$account}/media", $token, ['image_url' => $url, 'is_carousel_item' => 'true'])['id'] ?? '');
            }
            $container = $this->call('POST', "{$account}/media", $token, ['media_type' => 'CAROUSEL', 'children' => implode(',', $children), 'caption' => $post->caption()]);
        }
        $made = $this->call('POST', "{$account}/media_publish", $token, ['creation_id' => $container['id'] ?? '']);
        $mediaId = (string) ($made['id'] ?? '');
        $link = null;
        if ($mediaId !== '') {
            try {
                $permalink = $this->call('GET', $mediaId, $token, ['fields' => 'permalink'])['permalink'] ?? null;
                $link = is_string($permalink) ? $permalink : null;
            } catch (PageRefused|ChannelUnavailable) {
                $link = null; // published anyway: the link is a nicety
            }
        }

        return new NetworkResult('instagram', $mediaId, $link);
    }

    /** @return list<Comment> */
    private function facebookComments(ShopProfile $shop, string $token): array
    {
        $fields = 'id,message,comments.limit('.self::COMMENTS_PER_POST.'){id,message,created_time,from{id,name},comments.limit(10){id,from{id,name}}}';
        $data = $this->call('GET', "{$shop->pageId}/published_posts", $token, ['fields' => $fields, 'limit' => self::POSTS_READ])['data'] ?? [];
        $out = [];
        foreach (is_array($data) ? $data : [] as $post) {
            $excerpt = mb_substr((string) ($post['message'] ?? ''), 0, 80);
            foreach ($post['comments']['data'] ?? [] as $c) {
                $mine = array_filter($c['comments']['data'] ?? [], static fn (array $r): bool => ($r['from']['id'] ?? null) === $shop->pageId);
                $text = (string) ($c['message'] ?? '');
                if ($text !== '') {
                    $out[] = new Comment((string) $c['id'], 'facebook', (string) $post['id'], $excerpt, (string) ($c['from']['name'] ?? '?'), $text, $this->when($c['created_time'] ?? null), $mine !== []);
                }
            }
        }

        return $out;
    }

    /** @return list<Comment> */
    private function instagramComments(ShopProfile $shop, string $token): array
    {
        $fields = 'id,caption,comments.limit('.self::COMMENTS_PER_POST.'){id,text,username,timestamp,replies{id,username}}';
        $data = $this->call('GET', "{$shop->instagramId}/media", $token, ['fields' => $fields, 'limit' => self::POSTS_READ])['data'] ?? [];
        $me = mb_strtolower((string) $shop->instagramName);
        $out = [];
        foreach (is_array($data) ? $data : [] as $media) {
            $excerpt = mb_substr((string) ($media['caption'] ?? ''), 0, 80);
            foreach ($media['comments']['data'] ?? [] as $c) {
                if ($me !== '' && mb_strtolower((string) ($c['username'] ?? '')) === $me) {
                    continue; // the account's own reply
                }
                $mine = array_filter($c['replies']['data'] ?? [], static fn (array $r): bool => $me !== '' && mb_strtolower((string) ($r['username'] ?? '')) === $me);
                $out[] = new Comment((string) $c['id'], 'instagram', (string) $media['id'], $excerpt, (string) ($c['username'] ?? '?'), (string) ($c['text'] ?? ''), $this->when($c['timestamp'] ?? null), $mine !== []);
            }
        }

        return $out;
    }

    private function when(mixed $value): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable(str_replace('+0000', '+00:00', (string) $value));
        } catch (\Exception) {
            return $this->clock->now();
        }
    }
}
