<?php

declare(strict_types=1);

namespace Gnango\Marketing\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Marketing\Application\SocialSpace;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The owner's own social space: their Facebook Page and Instagram account, posts and comments. */
#[AsController]
#[Route('/api/v1/social')]
final readonly class SocialController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];

    public function __construct(private GatewayActorResolver $actors, private SocialSpace $space)
    {
    }

    #[Route('/space', methods: ['GET'])]
    public function space(Request $request): Response
    {
        return self::noStore(Views::space($this->space->space($this->actors->resolve($request))));
    }

    #[Route('/page/link', methods: ['POST'])]
    public function linkPage(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);

        return self::noStore(Views::space($this->space->linkPage($actor, JsonBody::string($body, 'ticket', 40000), JsonBody::string($body, 'account_id', 64))));
    }

    #[Route('/page', methods: ['DELETE'])]
    public function disconnect(Request $request): Response
    {
        return self::noStore(Views::space($this->space->disconnectPage($this->actors->resolve($request))));
    }

    #[Route('/posts', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $posts = $this->space->list($this->actors->resolve($request));

        return self::noStore(array_map(Views::post(...), $posts));
    }

    #[Route('/posts', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $in = self::postInput(JsonBody::read($request));
        $post = $this->space->compose($actor, $in['text'], $in['images'], $in['networks'], $in['link'], $in['product_id'], $in['scheduled_at'], $in['publish_now']);

        return self::noStore(Views::post($post), 201);
    }

    #[Route('/posts/{id}', requirements: self::ID, methods: ['PUT'])]
    public function update(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $in = self::postInput(JsonBody::read($request));

        return self::noStore(Views::post($this->space->update($actor, $id, $in['text'], $in['images'], $in['networks'], $in['link'], $in['scheduled_at'], $in['publish_now'])));
    }

    #[Route('/posts/{id}', requirements: self::ID, methods: ['DELETE'])]
    public function delete(string $id, Request $request): Response
    {
        $this->space->delete($this->actors->resolve($request), $id);

        return new Response(status: 204);
    }

    #[Route('/comments', methods: ['GET'])]
    public function comments(Request $request): Response
    {
        return self::noStore(array_map(Views::comment(...), $this->space->comments($this->actors->resolve($request))));
    }

    #[Route('/comments/reply', methods: ['POST'])]
    public function reply(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $network = JsonBody::string($body, 'network', 20);
        if (!in_array($network, ['facebook', 'instagram'], true)) {
            throw new InvalidValue('network is facebook or instagram', 'network');
        }
        $this->space->reply($actor, $network, JsonBody::string($body, 'comment_id', 80), JsonBody::string($body, 'text', 1000));

        return new Response(status: 204);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{text: string, images: list<string>, networks: list<string>, link: ?string, product_id: ?string, scheduled_at: ?\DateTimeImmutable, publish_now: bool}
     */
    private static function postInput(array $body): array
    {
        $text = $body['text'] ?? '';
        if (!is_string($text) || mb_strlen($text) > 2200) {
            throw new InvalidValue('text is at most 2200 characters', 'text');
        }
        $images = $body['images'] ?? [];
        $networks = $body['networks'] ?? null;
        if (!is_array($images) || count($images) > 10 || array_filter($images, static fn (mixed $i): bool => !is_string($i)) !== []) {
            throw new InvalidValue('images is a list of at most 10 addresses', 'images');
        }
        if (!is_array($networks) || $networks === [] || count($networks) > 2 || array_filter($networks, static fn (mixed $n): bool => !is_string($n)) !== []) {
            throw new InvalidValue('choose Facebook, Instagram or both', 'networks');
        }
        $product = $body['product_id'] ?? null;
        if ($product !== null && (!is_string($product) || !Ids::isValid($product))) {
            throw new InvalidValue('product_id must be a UUID', 'product_id');
        }
        $when = $body['scheduled_at'] ?? null;
        if ($when !== null) {
            try {
                $when = is_string($when) ? new \DateTimeImmutable($when) : throw new \InvalidArgumentException();
            } catch (\Exception) {
                throw new InvalidValue('scheduled_at is a date and time', 'scheduled_at');
            }
        }

        return [
            'text' => $text,
            'images' => array_values($images),
            'networks' => array_values($networks),
            'link' => JsonBody::optionalString($body, 'link', 1000),
            'product_id' => $product,
            'scheduled_at' => $when,
            'publish_now' => ($body['publish_now'] ?? false) === true,
        ];
    }

    /** @param array<mixed> $body */
    private static function noStore(array $body, int $status = 200): Response
    {
        return new JsonResponse($body, $status, ['Cache-Control' => Conditional::NO_STORE]);
    }
}
