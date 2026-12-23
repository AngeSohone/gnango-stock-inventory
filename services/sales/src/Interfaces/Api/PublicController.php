<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\Checkout;
use Gnango\Sales\Application\Payments;
use Gnango\Sales\Application\Receipts;
use Gnango\Sales\Application\Reviews;
use Gnango\Sales\Application\Storefronts;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\DeliveryOption;
use Gnango\Sales\Domain\PaymentMethod;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public endpoints, without sign-in: the payment page behind the links posted on social networks, the order's status, the courier's page,
 * the dev sandbox checkout, receipts and reviews. Orders and receipts are reached by an unguessable token, never by id. A public order
 * holds at most 20 units for 20 minutes; the gateway also rate-limits these routes per client address.
 */
#[AsController]
#[Route('/api/v1/public')]
final readonly class PublicController
{
    private const SHOP = ['shop_id' => '[0-9a-fA-F-]{36}'];
    private const SHOP_PRODUCT = ['shop_id' => '[0-9a-fA-F-]{36}', 'product_id' => '[0-9a-fA-F-]{36}'];
    private const SHORT = 'public, max-age=30';
    private const CHANNELS = ['facebook', 'instagram', 'whatsapp', 'tiktok', 'web', 'other'];

    public function __construct(
        private Storefronts $storefronts,
        private Checkout $checkout,
        private Payments $payments,
        private Receipts $receipts,
        private Reviews $reviews,
        private Clock $clock,
        private bool $sandbox,
        private string $webAppUrl,
        private string $shopUrlTemplate,
        private string $shopDomain,
    ) {
    }

    #[Route('/shops/{shop_id}/products/{product_id}', requirements: self::SHOP_PRODUCT, methods: ['GET'])]
    public function storefront(string $shop_id, string $product_id): JsonResponse
    {
        return new JsonResponse(Render::storefront($this->storefronts->product($shop_id, $product_id)), 200, ['Cache-Control' => self::SHORT]);
    }

    /** Place an order (requires Idempotency-Key); then poll it until the stock is held. */
    #[Route('/shops/{shop_id}/orders', requirements: self::SHOP, methods: ['POST'])]
    public function placeOrder(string $shop_id, Request $request): JsonResponse
    {
        $key = Params::idempotencyKey($request);
        $body = JsonBody::read($request);
        $items = [];
        if (isset($body['lines'])) {
            if (!is_array($body['lines']) || count($body['lines']) > 20) {
                throw new InvalidValue('lines holds at most 20 articles', 'lines');
            }
            foreach ($body['lines'] as $line) {
                $items[] = self::item($line);
            }
        } elseif (isset($body['variant_id'])) {
            $items[] = self::item(['variant_id' => $body['variant_id'], 'quantity' => $body['quantity'] ?? 1]);
        }
        [$order, $replayed] = $this->checkout->place(
            Params::uuid($shop_id, 'shop_id'),
            $key,
            $items,
            JsonBody::string($body, 'phone', 30),
            JsonBody::string($body, 'name', 120),
            Channel::parse(JsonBody::string($body, 'channel', 20)),
            Params::delivery($body, true) ?? throw new InvalidValue('delivery is required', 'delivery'),
            JsonBody::optionalString($body, 'social_handle', 200),
            Params::optionalUuid($body['campaign_id'] ?? null, 'campaign_id'),
            JsonBody::flag($body, 'whatsapp_consent'),
            DeliveryOption::parse(JsonBody::optionalString($body, 'delivery_option', 20) ?? 'standard'),
            JsonBody::flag($body, 'pay_on_delivery'),
            JsonBody::optionalString($body, 'email', 200),
            Params::language($body),
        );

        return new JsonResponse($this->order($order->token), 201, ['Cache-Control' => Conditional::NO_STORE] + ($replayed ? ['Idempotency-Replayed' => 'true'] : []));
    }

    /** An order's status (poll while placed). */
    #[Route('/orders/{token}', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function orderStatus(string $token): JsonResponse
    {
        return new JsonResponse($this->order($token), 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /** Start paying online: returns where to pay (checkout_url); paying again reuses the pending one. */
    #[Route('/orders/{token}/payments', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function pay(string $token, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $payment = $this->payments->start($token, PaymentMethod::parse(JsonBody::string($body, 'method', 20)));

        return new JsonResponse(Render::payment($payment), 201, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /** The link to post in a chat group: a preview card (image, name, price), then the payment page. */
    #[Route('/share/{shop_id}/{product_id}', requirements: self::SHOP_PRODUCT, methods: ['GET'])]
    public function share(string $shop_id, string $product_id, Request $request): Response
    {
        $page = $this->storefronts->product($shop_id, $product_id);
        $query = [];
        foreach (['v', 'c'] as $name) {
            $value = $request->query->get($name);
            if (is_string($value) && $value !== '') {
                $query[$name] = Params::uuid($value, $name);
            }
        }
        if (($ch = self::channel($request)) !== null) {
            $query['ch'] = $ch;
        }
        $target = rtrim($this->webAppUrl, '/')."/p/{$shop_id}/{$product_id}".($query === [] ? '' : '?'.http_build_query($query));
        $prices = array_values(array_filter(array_map(static fn ($v): ?Money => $v->price, $page->variants)));
        usort($prices, static fn (Money $a, Money $b): int => $a->amount <=> $b->amount);
        $price = $prices[0] ?? null;
        $title = $price !== null ? $page->product->name.' · '.self::plain($price).' '.$price->currency->value : $page->product->name;
        $description = mb_substr(trim((string) $page->product->description), 0, 160);
        $tags = [
            ['og:type', 'product'],
            ['og:site_name', $page->shop->name],
            ['og:title', $title],
            ['og:description', $page->product->description !== null && $description !== '' ? $page->shop->name.' · '.$description : ($description !== '' ? $description : $page->shop->name)],
            ['og:url', $request->getUri()],
        ];
        if ($page->product->images !== []) {
            $tags[] = ['og:image', $page->product->images[0]];
        }
        if ($price !== null) {
            $tags[] = ['product:price:amount', self::decimal($price)];
            $tags[] = ['product:price:currency', $price->currency->value];
        }

        return new Response(self::card($page->product->name, $title, $tags, $target), 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'public, max-age=300']);
    }

    /** The QR code of a pending payment's checkout, to pay from another device. */
    #[Route('/payments/{payment_id}/qr.svg', requirements: ['payment_id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function paymentQr(string $payment_id, Request $request): Response
    {
        $token = $request->query->get('t');
        if (!is_string($token) || strlen($token) < 8 || strlen($token) > 200) {
            throw new InvalidValue('t is the order token', 't');
        }

        return self::svg(QrSvg::of($this->payments->qrTarget($token, $payment_id)), 'no-store');
    }

    /** The QR code of a product's payment page (the customer picks the quantity, then pays). */
    #[Route('/shops/{shop_id}/products/{product_id}/qr.svg', requirements: self::SHOP_PRODUCT, methods: ['GET'])]
    public function productQr(string $shop_id, string $product_id, Request $request): Response
    {
        $this->storefronts->product($shop_id, $product_id); // 404 if not on sale
        $variant = Params::queryUuid($request, 'v');

        return self::svg(QrSvg::of(rtrim($this->webAppUrl, '/')."/p/{$shop_id}/{$product_id}".($variant !== null ? '?v='.$variant : '')), 'public, max-age=300');
    }

    /** The shop that has this subdomain (the web app asks it on `<slug>.example.com`). */
    #[Route('/shops/by-slug/{slug}', requirements: ['slug' => '[^/]+'], methods: ['GET'])]
    public function bySlug(string $slug): JsonResponse
    {
        $shop = $this->storefronts->bySlug($slug);

        return new JsonResponse(['shop_id' => $shop->shopId, 'name' => $shop->name, 'slug' => $shop->slug ?? $slug], 200, ['Cache-Control' => self::SHORT]);
    }

    /** TLS gate for the gateway: 200 when `domain` is `<slug>.<SHOP_DOMAIN>` of an existing shop. */
    #[Route('/shop-domains/ask', methods: ['GET'])]
    public function domainAsk(Request $request): Response
    {
        $base = strtolower(trim($this->shopDomain, '.'));
        $host = strtolower(trim((string) $request->query->get('domain', '')));
        $suffix = '.'.$base;
        if ($base === '' || mb_strlen($host) > 253 || !str_ends_with($host, $suffix) || str_contains(substr($host, 0, -strlen($suffix)), '.')) {
            return new Response('', 404);
        }
        try {
            $this->storefronts->bySlug(substr($host, 0, -strlen($suffix)));
        } catch (NotFound) {
            return new Response('', 404);
        }

        return new Response('', 200, ['Cache-Control' => 'no-store']);
    }

    /** The shop's catalogue: products on sale with their lowest price. */
    #[Route('/shops/{shop_id}/catalog', requirements: self::SHOP, methods: ['GET'])]
    public function catalog(string $shop_id): JsonResponse
    {
        return new JsonResponse(Render::catalog($this->storefronts->catalog($shop_id)), 200, ['Cache-Control' => self::SHORT]);
    }

    #[Route('/shops/{shop_id}/catalog/qr.svg', requirements: self::SHOP, methods: ['GET'])]
    public function catalogQr(string $shop_id): Response
    {
        return self::svg(QrSvg::of($this->catalogueUrl($this->storefronts->catalog($shop_id)->shop)), 'public, max-age=300');
    }

    /** The link to post for the whole catalogue: a preview card, then the catalogue. */
    #[Route('/share/{shop_id}', requirements: self::SHOP, methods: ['GET'])]
    public function catalogShare(string $shop_id, Request $request): Response
    {
        $page = $this->storefronts->catalog($shop_id);
        $ch = self::channel($request);
        $target = $this->catalogueUrl($page->shop).($ch !== null ? '?'.http_build_query(['ch' => $ch]) : '');
        $names = implode(', ', array_map(static fn ($i): string => $i->product->name, array_slice($page->items, 0, 4)));
        $about = $names !== '' ? count($page->items).' · '.$names : $page->shop->name;
        $tags = [['og:type', 'website'], ['og:site_name', $page->shop->name], ['og:title', $page->shop->name], ['og:description', mb_substr($about, 0, 200)], ['og:url', $request->getUri()]];
        $image = $page->shop->logo;
        foreach ($page->items as $i) {
            $image ??= $i->product->images[0] ?? null;
        }
        if ($image !== null) {
            $tags[] = ['og:image', $image];
        }

        return new Response(self::card($page->shop->name, $page->shop->name, $tags, $target), 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'public, max-age=300']);
    }

    /** The courier's page (payment on delivery): customer contact, address, amount to collect, status. */
    #[Route('/deliveries/{token}', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function courier(string $token): JsonResponse
    {
        return new JsonResponse(Render::courier($this->payments->courierDelivery($token), $this->clock->now()), 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /** The courier hands the order over: `cash: true` when they took the money. */
    #[Route('/deliveries/{token}/delivered', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function delivered(string $token, Request $request): JsonResponse
    {
        $body = trim($request->getContent()) === '' ? [] : JsonBody::read($request);

        return new JsonResponse(Render::courier($this->payments->confirmDelivery($token, JsonBody::flag($body, 'cash')), $this->clock->now()), 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /** The QR code the customer scans to pay the courier by SPI (their payment page). */
    #[Route('/deliveries/{token}/qr.svg', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function courierQr(string $token): Response
    {
        $view = $this->payments->courierDelivery($token);
        if (!$view->order->canPay($this->clock->now())) {
            throw new NotFound('this order is no longer waiting for payment');
        }

        return self::svg(QrSvg::of(rtrim($this->webAppUrl, '/').'/o/'.$view->order->token.'?pay=1'), 'no-store');
    }

    /** The QR code of an order's payment page (a vendor shows it; the customer pays on their phone). */
    #[Route('/orders/{token}/qr.svg', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function orderQr(string $token): Response
    {
        $view = $this->payments->publicOrder($token);
        if (!$view->order->canPay($this->clock->now())) {
            throw new NotFound('this order is no longer waiting for payment');
        }

        return self::svg(QrSvg::of(rtrim($this->webAppUrl, '/').'/o/'.$view->order->token), 'no-store');
    }

    /** Dev only: the sandbox checkout answers paid or refused. */
    #[Route('/payments/{payment_id}/sandbox', requirements: ['payment_id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function sandbox(string $payment_id, Request $request): JsonResponse
    {
        if (!$this->sandbox) {
            throw new NotFound('not found');
        }
        $body = JsonBody::read($request);
        $token = JsonBody::string($body, 'token', 64);
        if (strlen($token) < 10 || !is_bool($body['paid'] ?? null)) {
            throw new InvalidValue('send the order token and paid (true or false)', 'paid');
        }

        return new JsonResponse(Render::payment($this->payments->sandbox($token, $payment_id, $body['paid'])), 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /** A receipt (shared by link). */
    #[Route('/receipts/{token}', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function receipt(string $token): JsonResponse
    {
        [$sale, $shop] = $this->receipts->get($token);

        return new JsonResponse(['shop' => Render::shop($shop), 'sale' => Render::sale($sale, true)], 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    #[Route('/receipts/{token}/pdf', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function receiptPdf(string $token): Response
    {
        [$sale, $pdf] = $this->receipts->pdf($token);

        return new Response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="recu-'.$sale->receiptNumber.'.pdf"', 'Cache-Control' => Conditional::NO_STORE]);
    }

    /** The review page of a paid order: its products, with the customer's reviews (the email's link). */
    #[Route('/orders/{token}/reviews', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function reviewForm(string $token): JsonResponse
    {
        $form = $this->reviews->form($token);

        return new JsonResponse([
            'shop' => Render::shop($form['shop']),
            'order_number' => $form['order']->number,
            'shop_review' => $form['shop_review'] === null ? null : Render::review($form['shop_review']),
            'items' => array_map(static fn (array $i): array => ['product_id' => $i['product_id'], 'name' => $i['name'], 'image' => $i['image'], 'review' => $i['review'] === null ? null : Render::review($i['review'])], $form['items']),
        ], 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /** Rate a product of a paid order (1 to 5, with a comment); sending again changes the review. */
    #[Route('/orders/{token}/reviews/{product_id}', requirements: ['token' => '[A-Za-z0-9_-]+', 'product_id' => '[0-9a-fA-F-]{36}'], methods: ['PUT'])]
    public function submitReview(string $token, string $product_id, Request $request): JsonResponse
    {
        return $this->submit($token, Params::uuid($product_id, 'product_id'), $request);
    }

    /** Rate the shop itself after a paid order. */
    #[Route('/orders/{token}/shop-review', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['PUT'])]
    public function submitShopReview(string $token, Request $request): JsonResponse
    {
        return $this->submit($token, null, $request);
    }

    /** What customers say about the shop (average and latest reviews). */
    #[Route('/shops/{shop_id}/reviews', requirements: self::SHOP, methods: ['GET'])]
    public function shopReviews(string $shop_id): JsonResponse
    {
        return $this->summary($shop_id, $shop_id);
    }

    /** What customers say about a product (average and latest reviews). */
    #[Route('/shops/{shop_id}/products/{product_id}/reviews', requirements: self::SHOP_PRODUCT, methods: ['GET'])]
    public function productReviews(string $shop_id, string $product_id): JsonResponse
    {
        return $this->summary($shop_id, $product_id);
    }

    private function summary(string $shopId, string $productId): JsonResponse
    {
        $found = $this->reviews->ofProduct(Params::uuid($shopId, 'shop_id'), Params::uuid($productId, 'product_id'));

        return new JsonResponse(['count' => $found['summary']['count'], 'average' => $found['summary']['average'], 'reviews' => array_map(Render::review(...), $found['reviews'])], 200, ['Cache-Control' => self::SHORT]);
    }

    private function submit(string $token, ?string $productId, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        if (!is_int($body['rating'] ?? null) || $body['rating'] < 1 || $body['rating'] > 5) {
            throw new InvalidValue('rating is a whole number from 1 to 5', 'rating');
        }

        return new JsonResponse(Render::review($this->reviews->write($token, $productId, $body['rating'], JsonBody::optionalString($body, 'comment', 1000))), 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /** @return array<string, mixed> */
    private function order(string $token): array
    {
        return Render::publicOrder($this->payments->publicOrder($token), $this->clock->now());
    }

    private function catalogueUrl(\Gnango\Sales\Domain\ShopProfile $shop): string
    {
        if ($this->shopUrlTemplate !== '' && $shop->slug !== null) {
            return rtrim(str_replace('{slug}', $shop->slug, $this->shopUrlTemplate), '/');
        }

        return rtrim($this->webAppUrl, '/').'/c/'.$shop->shopId;
    }

    /** @return array{variant_id: string, quantity: int} */
    private static function item(mixed $line): array
    {
        if (!is_array($line) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > 999) {
            throw new InvalidValue('each article needs a quantity from 1 to 999', 'lines');
        }

        return ['variant_id' => Params::uuid($line['variant_id'] ?? null, 'variant_id'), 'quantity' => $line['quantity']];
    }

    private static function channel(Request $request): ?string
    {
        $ch = $request->query->get('ch');
        if (!is_string($ch) || $ch === '') {
            return null;
        }

        return in_array($ch, self::CHANNELS, true) ? $ch : throw new InvalidValue('unknown channel', 'ch');
    }

    private static function svg(string $svg, string $cache): Response
    {
        return new Response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => $cache]);
    }

    private static function decimal(Money $m): string
    {
        $exponent = $m->currency->exponent();

        return number_format($m->amount / (10 ** $exponent), $exponent, '.', '');
    }

    /** `15 000` or `12.90`. */
    private static function plain(Money $m): string
    {
        $exponent = $m->currency->exponent();

        return number_format($m->amount / (10 ** $exponent), $exponent, '.', ' ');
    }

    /**
     * What chat apps build their link preview from (Open Graph tags, no scripts), then the person goes to the page.
     *
     * @param list<array{0: string, 1: string}> $tags
     */
    private static function card(string $name, string $title, array $tags, string $target): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $meta = implode("\n", array_map(static fn (array $t): string => '<meta property="'.$e($t[0]).'" content="'.$e($t[1]).'">', $tags));

        return '<!doctype html><html><head><meta charset="utf-8"><title>'.$e($title)."</title>\n{$meta}\n"
            ."<meta name=\"twitter:card\" content=\"summary_large_image\">\n"
            .'<meta http-equiv="refresh" content="0;url='.$e($target).'"></head>'
            .'<body><a href="'.$e($target).'">'.$e($name).'</a></body></html>';
    }
}
