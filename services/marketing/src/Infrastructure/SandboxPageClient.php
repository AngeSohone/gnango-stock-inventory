<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Clock\Clock;
use Gnango\Marketing\Application\PageClient;
use Gnango\Marketing\Domain\Comment;
use Gnango\Marketing\Domain\NetworkResult;
use Gnango\Marketing\Domain\ShopProfile;
use Gnango\Marketing\Domain\SocialPost;

/** Dev: nothing leaves Gnango. A few comments to answer, and replies are remembered. */
final class SandboxPageClient implements PageClient
{
    /** @var list<SocialPost> */
    public array $published = [];
    /** @var array<string, list<string>> */
    public array $replies = [];

    public function __construct(private readonly Clock $clock)
    {
    }

    public function publish(ShopProfile $shop, string $token, SocialPost $post): array
    {
        $this->published[] = $post;

        return array_map(static fn (string $n): NetworkResult => new NetworkResult($n, "sandbox-{$n}-".substr($post->id, -6)), $post->networks);
    }

    public function comments(ShopProfile $shop, string $token, array $networks, int $limit): array
    {
        $now = $this->clock->now();
        $demo = [
            ['facebook', 'c-fb-1', 'Awa Diop', 'Il est encore disponible en taille M ?', 12],
            ['facebook', 'c-fb-2', 'Moussa K.', 'Livraison possible à Thiès ?', 95],
            ['instagram', 'c-ig-1', 'mode_dakar', 'Magnifique ! Quel prix ?', 40],
            ['instagram', 'c-ig-2', 'fatou.s', 'Je prends le bleu 😍', 300],
        ];
        $out = [];
        foreach ($demo as [$network, $id, $author, $text, $age]) {
            if (in_array($network, $networks, true)) {
                $out[] = new Comment($id, $network, "post-{$network}", 'Nouvelle collection wax', $author, $text, $now->modify("-{$age} minutes"), isset($this->replies[$id]), $this->replies[$id] ?? []);
            }
        }

        return array_slice($out, 0, $limit);
    }

    public function reply(ShopProfile $shop, string $token, string $network, string $commentId, string $text): string
    {
        $this->replies[$commentId][] = $text;

        return 'sandbox-reply-'.count($this->replies[$commentId]);
    }
}
