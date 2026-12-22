<?php

declare(strict_types=1);

namespace Gnango\Marketing\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Marketing\Application\ConnectPage;
use Gnango\Marketing\Application\CreatePost;
use Gnango\Marketing\Application\GetPage;
use Gnango\Marketing\Application\ListPosts;
use Gnango\Marketing\Domain\Network;
use Gnango\Marketing\Domain\SocialPost;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/social')]
final readonly class SocialController
{
    public function __construct(
        private GatewayActorResolver $actors,
        private ConnectPage $connectPage,
        private GetPage $getPage,
        private CreatePost $createPost,
        private ListPosts $listPosts,
    ) {
    }

    #[Route('/page', methods: ['PUT'])]
    public function connect(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $instagram = isset($body['instagram_id']) && is_string($body['instagram_id']) && $body['instagram_id'] !== '' ? $body['instagram_id'] : null;
        $instagramName = isset($body['instagram_name']) && is_string($body['instagram_name']) ? $body['instagram_name'] : null;
        $actor = $this->actors->resolve($request);
        ($this->connectPage)($actor, JsonBody::string($body, 'page_id', 30), JsonBody::string($body, 'page_name', 200), $instagram, $instagramName);

        return new JsonResponse(($this->getPage)($actor));
    }

    #[Route('/page', methods: ['GET'])]
    public function page(Request $request): JsonResponse
    {
        return new JsonResponse(['page' => ($this->getPage)($this->actors->resolve($request))]);
    }

    #[Route('/posts', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $raw = $body['networks'] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidValue('networks must be a list', 'networks');
        }
        $networks = array_map(static fn (mixed $n): Network => Network::parse(is_string($n) ? $n : ''), $raw);
        $at = null;
        if (isset($body['scheduled_at'])) {
            try {
                $at = new \DateTimeImmutable(is_string($body['scheduled_at']) ? $body['scheduled_at'] : '');
            } catch (\Exception) {
                throw new InvalidValue('scheduled_at must be an ISO 8601 date and time', 'scheduled_at');
            }
        }
        $post = ($this->createPost)($this->actors->resolve($request), JsonBody::string($body, 'text', SocialPost::TEXT_MAX), $networks, $at, ($body['publish_now'] ?? false) === true);

        return new JsonResponse($post->toArray(), 201, ['Location' => '/api/v1/social/posts/'.$post->id]);
    }

    #[Route('/posts', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $posts = ($this->listPosts)($this->actors->resolve($request), $request->query->getInt('limit', 50));

        return new JsonResponse(['items' => array_map(static fn (SocialPost $p): array => $p->toArray(), $posts)]);
    }

    #[Route('/posts/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        if (!Ids::isValid($id)) {
            throw new InvalidValue('id must be a UUID', 'id');
        }

        return new JsonResponse($this->listPosts->one($this->actors->resolve($request), $id)->toArray());
    }
}
