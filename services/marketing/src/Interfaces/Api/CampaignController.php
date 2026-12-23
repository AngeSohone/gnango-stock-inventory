<?php

declare(strict_types=1);

namespace Gnango\Marketing\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\Cursor;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Marketing\Application\Campaigns;
use Gnango\Marketing\Application\Settings;
use Gnango\Marketing\Domain\Campaign;
use Gnango\Marketing\Domain\Channel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1')]
final readonly class CampaignController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];

    public function __construct(private GatewayActorResolver $actors, private Campaigns $campaigns, private Settings $settings)
    {
    }

    #[Route('/campaigns', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $limit = $request->query->getInt('limit', 20);
        if ($limit < 1 || $limit > 100) {
            throw new InvalidValue('limit is 1 to 100', 'limit');
        }
        $supplyId = self::queryUuid($request, 'supply_id');
        $productId = self::queryUuid($request, 'product_id');
        $catalog = filter_var($request->query->get('catalog', 'false'), \FILTER_VALIDATE_BOOLEAN);
        $cursor = $request->query->get('cursor');
        $items = $this->campaigns->list($actor, $supplyId, $productId, $catalog, Cursor::decode(is_string($cursor) ? $cursor : null), $limit);
        $single = $supplyId !== null || $productId !== null || $catalog;
        $body = [
            'items' => array_map(fn (Campaign $c): array => Views::campaign($c, $this->settings->storefrontUrl), $items),
            'next_cursor' => count($items) === $limit && !$single ? Cursor::encode($items[array_key_last($items)]->id) : null,
        ];

        // content: items follow the products
        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), json_encode($body, \JSON_THROW_ON_ERROR)]));
    }

    #[Route('/campaigns', methods: ['POST'])]
    public function prepare(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $supply = $body['supply_id'] ?? null;
        $product = $body['product_id'] ?? null;
        $catalog = ($body['catalog'] ?? false) === true;
        if (count(array_filter([$supply !== null, $product !== null, $catalog])) !== 1) {
            throw new InvalidValue('give supply_id (with lines), product_id, or catalog');
        }
        if ($catalog) {
            $campaign = $this->campaigns->prepareCatalog($actor);
        } elseif ($product !== null) {
            $campaign = $this->campaigns->prepareProduct($actor, self::uuid($product, 'product_id'));
        } else {
            $lines = $body['lines'] ?? [];
            if (!is_array($lines) || $lines === [] || count($lines) > 500) {
                throw new InvalidValue('a supply campaign needs its received lines (1 to 500)', 'lines');
            }
            $parsed = [];
            foreach ($lines as $line) {
                if (!is_array($line) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 0) {
                    throw new InvalidValue('a line needs a variant_id and a quantity of 0 or more', 'lines');
                }
                $label = $line['label'] ?? '';
                if (!is_string($label) || mb_strlen($label) > 250) {
                    throw new InvalidValue('a label is at most 250 characters', 'lines');
                }
                $parsed[] = [self::uuid($line['variant_id'] ?? null, 'variant_id'), $label, $line['quantity']];
            }
            $campaign = $this->campaigns->prepareSupply($actor, self::uuid($supply, 'supply_id'), $parsed);
        }

        return $this->one($request, $campaign, 201);
    }

    #[Route('/campaigns/{id}', requirements: self::ID, methods: ['GET'])]
    public function get(string $id, Request $request): Response
    {
        return $this->one($request, $this->campaigns->get($this->actors->resolve($request), $id));
    }

    #[Route('/campaigns/{id}/publish', requirements: self::ID, methods: ['POST'])]
    public function publish(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $raw = JsonBody::read($request)['channels'] ?? null;
        if (!is_array($raw) || $raw === []) {
            throw new InvalidValue('choose at least one channel', 'channels');
        }
        $channels = array_map(static fn (mixed $c): Channel => is_string($c) ? (Channel::tryFrom($c) ?? throw new InvalidValue('unknown channel', 'channels')) : throw new InvalidValue('unknown channel', 'channels'), array_values($raw));

        return $this->one($request, $this->campaigns->publish($actor, $id, $channels, IfMatch::version($request)));
    }

    #[Route('/shop/channels', methods: ['GET'])]
    public function channels(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $out = array_map(Views::channel(...), $this->campaigns->channels($actor));

        return Conditional::json($request, $out, Conditional::weak([$actor->shop(), json_encode($out, \JSON_THROW_ON_ERROR)]));
    }

    // The ETag is the campaign version (If-Match on publish), but the items follow the products (photos, prices edited since):
    // never stored, so a 304 can't serve stale details.
    private function one(Request $request, Campaign $campaign, int $status = 200): Response
    {
        return Conditional::json($request, Views::campaign($campaign, $this->settings->storefrontUrl), Conditional::strong($campaign->version()), Conditional::NO_STORE, $status);
    }

    private static function uuid(mixed $value, string $field): string
    {
        if (!is_string($value) || !Ids::isValid($value)) {
            throw new InvalidValue("{$field} must be a UUID", $field);
        }

        return $value;
    }

    private static function queryUuid(Request $request, string $field): ?string
    {
        $value = $request->query->get($field);

        return $value === null || $value === '' ? null : self::uuid($value, $field);
    }
}
