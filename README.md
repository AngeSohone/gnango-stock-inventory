# Gnango, PHP version

The Gnango monorepo rewritten in **PHP 8.3 + Symfony 7**: five services (account, catalog, inventory, marketing, sales) in one repository, same architecture as the Python version (Clean Architecture, events, shop isolation, identity from the gateway's headers). This is a **skeleton with a first end-to-end slice**, not a port of every feature.

## What exists

| Service | State |
|---|---|
| account | **Shop and team.** The country decides the market (UEMOA, Europe, rest of the world), the currencies allowed (XOF only in UEMOA) and the VAT a shop starts with (`GET /api/v1/meta/countries`). An administrator opens a shop (`POST /api/v1/shops`: name, country, currency, `product_types`; its owner joins by invitation); with `SELF_SERVICE_SHOPS=true` a signed-in user with a verified email opens their own and becomes its owner. Each shop has an address (`slug`, 3 to 40 characters, reserved names refused, derived from the name and unique across shops: `awa-wax`, `awa-wax-2`; `SLUG_TAKEN`). The owner edits the profile with `PATCH /api/v1/shop` under `If-Match` (`ETag` is the version; `428` without it, `409 VERSION_CONFLICT` if stale): name, address, currency, VAT, languages, return window, delivery fee, free-delivery threshold, express fee, logo, PayPal (email or paypal.me), bank account (IBAN checked mod 97, BIC), SIRET (Luhn). Team: `GET/PATCH /api/v1/members` (a shop keeps at least one active owner), invitations (`POST/GET /api/v1/invitations`, `DELETE …/{id}`, `POST …/{token}/accept`): a 7-day one-time link, accepted only by the verified account of the invited address, counted against the plan's users (`402 PLAN_LIMIT_REACHED`). `GET /api/v1/me` lists the user's shops; `GET /api/v1/authz` is the gateway's forward-auth (user + `X-Shop-Id` → role, permissions, plan, status, features; a suspended or expired shop is refused with `403 SHOP_SUSPENDED` except for its billing). Events: `account.shop.created.v1`, **`account.shop.updated.v1`** (the whole profile, versioned), `account.member.added/updated/invited.v1`. catalog and marketing keep name and currency from the created and updated events; **sales takes VAT, delivery fees, PayPal and bank account from `account.shop.updated.v1`** (account is the source of truth: what sales saved itself with `PUT /api/v1/settings` is overwritten by the next announcement). **Persisted in PostgreSQL** (RLS on shops, members and invitations; the outbox carries the events). **Subscription**: a shop opens on the free demo (Starter, 30 days, status `trial`); an administrator sets plan (starter/standard/business), status (trial/active/expired/suspended), end of period and the payout accounts they checked (`PUT /api/v1/shops/{id}/subscription`, the same call again re-sends the state); a demo or period that ended counts as `expired` without anyone changing it. Every change publishes `account.subscription.changed.v1` with the whole state and an `aggregateversion`, so a consumer ignores a late one. The gateway forwards the token's identity in `X-Gnango-User-Id`, `-Role`, `-Shop-Id` and, for the user-level calls (`/me`, accepting an invitation, self-service opening), `X-Gnango-User-Email`, `X-Gnango-Email-Verified` and `X-Gnango-User-Name`. **Billing**: `GET /api/v1/shop/subscription` (plan, status, period, features, limits), `GET /api/v1/shop/billing` (prices in the shop's currency, how it pays online: SPI in the UEMOA, Stripe elsewhere, and its payments) and `POST /api/v1/shop/billing/payments` (plan, 1 to 24 months → a `checkout_url`); only the provider's confirmation extends the period (idempotent, row lock), reopens a shop blocked for non-payment and announces `account.subscription.paid.v1` + `account.subscription.changed.v1`. With no provider configured (production) the owner is told to contact Gnango; `PAYMENTS_SANDBOX=true` (development, tests) turns on a sandbox checkout page the owner confirms with `POST /api/v1/shop/billing/sandbox/{id}`. Administrators edit the plans (`PUT /api/v1/admin/plans/{plan}`: features, user and product limits, monthly prices; stored in `plan_settings`, defaults in the code), suspend a shop (`POST/DELETE /api/v1/admin/shops/{id}/suspension`; `non_payment` is lifted by the next payment, `other` only by an administrator), record money received outside the app (`POST /api/v1/admin/shops/{id}/payments`: cash, transfer, mobile money) and read what Gnango earned per country and currency with the VAT split out (`GET /api/v1/admin/earnings?start&end&country&format=csv`). `PUT /api/v1/shops/{id}/subscription` also takes `period_start` and `overrides` (a feature on or off for one shop). The state announced always carries the features the shop can use *now* (none while it is blocked). A shop already subscribed learns an edited plan the next time its subscription is published (`PUT …/subscription` again re-sends it). Not ported yet: invitation e-mails (the event carries the token a mailer needs; the API returns the link), payout-account submission by the owner, PayPal and Stripe onboarding |
| inventory | stock per variant and location: receive goods, correct a count, record a loss (owner writes, vendor reads), never below zero (409), a journal of every movement; knows the variants from `catalog.product.created.v1`; `inventory.stock.changed.v1` event. **Persisted in PostgreSQL** (RLS, outbox, `FOR UPDATE` on the stock row). a paid order (`sales.order.paid.v1`) takes its quantities out of the default location (reason `sale`, the order id as reference, once per delivery); a refund (`sales.order.refunded.v1`) brings them back (reason `return`); a sale may leave the level negative (the goods left, a recount is due) while manual removals never can. Not ported yet: costs, supplies, reservations, returns |
| catalog | create / read / list products with variants (owner writes, vendor reads), references unique per shop, strict shop isolation; `catalog.product.created.v1` event. **Persisted in PostgreSQL**: migrations, DBAL repository, transactional outbox, row-level security |
| marketing | the owner's **social space**: connect a Facebook Page (and Instagram account), write a post, keep it as a draft, schedule it or publish it now; a periodic job (`PublishDuePosts`, every 60 s in the worker) sends due posts, status `published` / `partial` / `failed`; `marketing.social.post.published.v1` event; shop name and currency from `account.shop.created.v1`. **Persisted in PostgreSQL** (RLS, outbox, row lock so a post is never sent twice). The network client is `UnconfiguredPageClient`: posts are recorded as failed with a clear reason until the Meta Graph client (tokens, app review) is written. Not ported yet: comments, catalogue campaigns, TikTok, WhatsApp |
| sales | orders with four statuses: **created → paid → shipped → refunded**. A seller records a sale paid at once (cash or mobile money, any channel: store, Facebook, Instagram, WhatsApp, TikTok, web); a customer orders from the public link (`/api/v1/public/...`, the token is the only key) and pays by PayPal or bank transfer (instructions with a paypal.me link or an EPC QR for euros), and the owner confirms the money. Numbers per shop (`C-000042`) and receipts per year (`2026-000042`), VAT included in the prices (summed per line), delivery fee and express option computed by the shop's settings (`/api/v1/settings`, owner; account announces the shop profile and its latest version wins), delivery address, tracking, JSON receipt. Events `created`, `paid`, `shipped`, `refunded`. **Persisted in PostgreSQL** (RLS, outbox, row lock so an order is paid or refunded once, gap-free numbers). **Customers**: a book per shop keyed by phone number in international format (E.164, `PHONE_TAKEN` / `EMAIL_TAKEN` on duplicates), fed by every order (name, social handle of the channel, email when free), purchase totals counted when an order is paid, notes, edit with a `version` check (`VERSION_CONFLICT`), WhatsApp opt-in recorded (`unknown/requested/granted/declined/withdrawn`; a shop cannot re-grant after a refusal), event `sales.customer.changed.v1`. **Reviews**: a customer who paid rates 1 to 5 a product or the shop behind the order link (one per order and subject, editable, shown as `Awa D.`); public summary and list of the visible ones, the owner hides. **Charges** (owner only): rent, salaries, transport, marketing, utilities, taxes, other, entered per day (`/api/v1/expenses`). **Analytics** from the paid orders (a refunded one is not revenue): `/api/v1/analytics` (revenue, VAT, average basket, trend against the period before, per day, per channel, best and worst products), `/analytics/monthly` (owner: revenue, VAT, charges, result, carts started/paid/abandoned after 24 h, conversion, projection of the running month), `/analytics/customers` (by country and city of delivery, best customers). **Online payments**: card (Stripe Connect direct charges on the shop's own account), PayPal checkout (for Partners, EUR/USD) and SPI (placeholder contract, to adapt to the participant's API), each configured from the environment (`.env.example`); `GET/POST /api/v1/public/orders/{token}/payment` lists the methods and starts a checkout; only the provider's signed webhook (`/api/v1/public/webhooks/{stripe,paypal,spi}`) confirms a payment, after checking session, account, amount and currency; idempotent; the payer's name, email and country/city complete the customer. The provider accounts and the plan come from `account.subscription.changed.v1`; once the plan is known the charges and the analysis need the `analytics` feature (402 `PLAN_FEATURE_REQUIRED`). The HTTP clients are tested against simulated servers only, never against the real providers. Not ported yet: review invitation e-mails, WhatsApp opt-in messages, PDF receipts, e-mails, couriers, promotions |
| `libs/kernel` | clock, domain errors, aggregate root and events, money (XOF, EUR, USD), roles and permissions, gateway actor resolver, JSON error format, service kernel |

## Persistence (the five services)

- **Repositories are interfaces**; tests use the in-memory ones, every other environment uses `DbalProductRepository` (Doctrine DBAL, no ORM: plain SQL, one query for all the variants of a page).
- **One unit of work per use case** (`UnitOfWork::transactional($shopId, …)`): one transaction that first runs `set_config('app.shop_id', …, true)`, so PostgreSQL **row-level security** (same policy as the Python services, `FORCE`d on the owner) only shows that shop's rows. Outside a unit of work nothing is visible and nothing can be written (fail closed). The `shop_id` conditions in the SQL are a second line of defence, never the first.
- **Transactional outbox**: the CloudEvents envelope is written to the `outbox` table in the same transaction as the product, so an event exists if and only if the change was committed. A **relay** publishes it to the broker afterwards (below).
- **Migrations** are `services/<svc>/migrations/NNNN_name.sql`, applied in order by `bin/migrate.php` (each in one transaction, recorded with a checksum in `schema_migrations`; editing an applied file is refused: add a new one).
- The application must connect as a **non-superuser** (superusers bypass RLS): `deploy/postgres-init.sql` creates the `catalog` role that way.
- `UNIQUE (shop_id, sku)` backs the "reference unique per shop" rule even when two requests race.

## Events: outbox relay, broker, consumer, inbox

```
service DB                                  events DB (shared, own role)                 service DB
 outbox ──OutboxRelay──▶ broker_events + broker_deliveries ──BrokerConsumer──▶ handler + inbox (one transaction)
```

- **`OutboxRelay`** publishes unpublished outbox rows in creation order (`FOR UPDATE SKIP LOCKED`, so several relays can run). A row is marked published only after the broker stored the event; if the broker is down, the rows stay in order with `attempts` and `last_error`.
- **The broker is PostgreSQL**, with **the same tables as the Python services** (`broker_events`, `broker_subscriptions`, `broker_deliveries`): a PHP and a Python service can share one `events` database. Publishing stores the event and one delivery per subscribed consumer in one statement (`ON CONFLICT (id) DO NOTHING`: the same event twice is stored once), then `NOTIFY` wakes the consumers.
- **`BrokerConsumer`** claims due deliveries with a lease, so a worker that dies gives them back. A failed handler is retried after `retryDelay`; after `maxAttempts` the delivery is parked as `dead` (alert on `SELECT count(*) FROM broker_deliveries WHERE state = 'dead'`). As with RabbitMQ, an event published before a consumer first subscribed is not delivered to it. Handled events are purged after 7 days.
- **Inbox**: `HandlerRegistry` wraps every handler so that one delivery is **one transaction scoped to the event's shop**: inbox insert, handler, commit. A message delivered twice is handled once; a handler that throws rolls the inbox row back, so the redelivery is handled.
- **Writing a handler**: an invokable class with `#[AsEventHandler('account.shop.created.v1')]` and `__invoke(array $envelope): void`. The container finds it by itself (see catalog's `OnShopCreated`, which keeps each shop's currency in `shop_settings`).
- **Running it**: `php bin/worker.php <service>` (one process per service: relay + consumer, stops cleanly on SIGTERM/SIGINT when `pcntl` is available) with `DATABASE_URL` and `EVENTS_DATABASE_URL`. `make up` starts the workers of the five services; the `events` role and database are created by `deploy/postgres-init.sql`.

- **Platform-level work**: `UnitOfWork::system()` runs a transaction with `app.bypass_rls = 'on'` (opening a shop, an administrator reading any shop). Shop identities never reach it: `GetShop` uses `transactional($shopId)` for owners and vendors.
- **Periodic jobs**: a class implementing `PeriodicJob` (`intervalSeconds()`, `__invoke(): int`) is found by autoconfiguration and run by the worker on its timer (marketing's `PublishDuePosts`).
- **End to end**: `tests/Integration/AccountToCatalogTest` opens a shop in account and checks that catalog knows it after the relay and the consumer ran.

All five services are persisted. A new service follows the catalog's recipe: migration, DBAL repository, use cases through the unit of work, `persistent()` in the kernel.

## Layout

```
libs/kernel/src            shared building blocks (no service knowledge)
services/<svc>/src
    Domain/                pure PHP: aggregates, value objects, events
    Application/           use cases and repository interfaces
    Infrastructure/        repositories (in memory today)
    Interfaces/Api/        Symfony controllers (attribute routes)
services/<svc>/config      container wiring
services/<svc>/public      front controller
tests/ArchitectureTest.php the layer and independence rules (PHP counterpart of import-linter)
```

One `vendor/` for the whole repository; each service has its own `Kernel` and front controller, and the `Containerfile` builds one image per service (`--build-arg SERVICE=catalog`), like the Python monorepo.

## Commands

PHP is not needed on your machine: the Makefile runs everything in the dev image built from `Containerfile.dev` (Podman). Set `PHP_RUN=` to use a local PHP that has `pdo_pgsql`.

```
make install     composer install
make dev-image   build the PHP dev image once (PHP 8.3 + PostgreSQL driver)
make test        PHPUnit (unit, API, architecture), no database
make test-integration  PHPUnit against a throw-away PostgreSQL (Podman): migrations, repository, outbox, RLS
make stan        PHPStan level 8
make cs          code style check
make run-catalog one service on http://localhost:8000
make migrate SERVICE=catalog DATABASE_URL=postgresql://…   apply migrations
make up          PostgreSQL, the catalog migration, then the five services (ports 8101 to 8105)
```

Try it (identity comes from the headers the gateway will set, so send them yourself in dev):

```
curl -X POST localhost:8000/api/v1/shops -H 'X-Gnango-User-Id: 0192e3a0-0000-7000-8000-000000000001' \
  -H 'X-Gnango-Role: admin' -H 'Content-Type: application/json' -d '{"name":"Boutique Awa","currency":"XOF"}'
```

## Rules that carry over from the Python version

- A service is reachable **only through the gateway**; it trusts `X-Gnango-User-Id`, `X-Gnango-Shop-Id`, `X-Gnango-Role` and never reads them from the body.
- Every repository method takes the shop id: another shop's data does not exist.
- Money is an integer of the smallest unit (XOF has none).
- Errors always leave as `{"code", "message", "details"}`.
- Services do not import each other; they talk through events and HTTP.

## Not done yet

The same persistence, handlers and worker for the other four services (all five are done), Keycloak and the gateway, the other services' features (campaigns, orders and payments), OpenAPI contracts, the web app and the mobile app (they can keep calling these APIs once the contracts match), observability, and a production runtime (FrankenPHP or PHP-FPM behind Caddy: the built-in server in the `Containerfile` is for development only).
