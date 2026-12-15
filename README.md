# Eneba Backend

A Laravel 13 API for a digital game-key marketplace. Buyers browse offers, reserve stock, pay through Stripe Checkout, and reveal purchased keys. Sellers manage offers and inventory, view their orders, and transfer earnings through Stripe Connect. Administrators manage the catalog and sellers, issue refunds, and investigate payment activity.

[Local setup](#local-setup) · [API reference](#api-reference) · [API overview](#api-overview) · [Buying and delivery](#buying-and-delivery) · [Stripe setup](#stripe-setup) · [Financial operations](#financial-operations) · [Testing](#testing)

## API reference

- [OpenAPI 3.1 specification](docs/openapi.yaml) covers all 59 API operations, including Sanctum authentication, request and response schemas, validation errors, and Stripe webhooks. It also documents the browser routes and both health check response formats.
- Import the [Eneba API Postman collection](postman/Eneba%20API.postman_collection.json) to exercise complete buyer, seller, and administrator workflows. Follow the [Postman setup guide](postman/README.md) to create the disposable test environment and run either test folder independently.

## Local setup

Install PHP 8.5, Composer, and Docker with the Compose plugin. The host PHP version matches CI. The Sail container uses the PHP 8.6 runtime defined in [compose.yaml](compose.yaml), with MySQL 8.4, Redis, and Mailpit as companion services.

From a fresh checkout, install dependencies and create the local environment:

```sh
composer install
cp .env.example .env
php artisan key:generate
```

Set or confirm the following in `.env`. `VITE_PORT=5174` keeps Sail's published Vite port clear of a separate frontend on port 5173.

```dotenv
APP_URL=http://localhost:8000
APP_PORT=8000
FRONTEND_URL=http://localhost:5173
VITE_PORT=5174

DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=laravel
DB_USERNAME=sail
DB_PASSWORD=password

REDIS_HOST=redis
REDIS_PORT=6379
QUEUE_CONNECTION=database

MAIL_MAILER=smtp
MAIL_HOST=mailpit
MAIL_PORT=1025
```

Generate an inventory secret and set `PRODUCT_KEY_HMAC_SECRET` to the printed value. Keep the same value for the lifetime of the local inventory database.

```sh
php -r 'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;'
```

Start Sail, apply migrations, and request the JSON health status. A healthy API returns HTTP 200 with `{"status":"up"}`. Opening `/up` in a browser shows the HTML status page.

```sh
./vendor/bin/sail up -d --wait
./vendor/bin/sail artisan migrate
curl --fail --silent --show-error -H 'Accept: application/json' http://localhost:8000/up
```

Run the queue worker and scheduler in separate terminals. The worker sends account emails and handles Stripe jobs. The scheduler releases expired stock reservations, closes stale Checkout Sessions, and dispatches recovery work.

```sh
./vendor/bin/sail artisan queue:work --tries=3 --backoff=10
```

```sh
./vendor/bin/sail artisan schedule:work
```

Open [Mailpit](http://localhost:8025) to read verification and password reset emails. The catalog starts empty. To populate it, register and verify a local account, then grant that account administrator access in your local database. Replace the example email with the address you registered.

```sh
./vendor/bin/sail artisan tinker --execute='$user = \App\Models\User::where("email", "admin@example.test")->firstOrFail(); $user->is_admin = true; $user->save();'
```

Use the admin API to create an active product and an active seller linked to a verified seller account. As the seller owner, create an active offer, then add a test key before trying checkout. The default [database seeder](database/seeders/DatabaseSeeder.php) creates only a sample user.

If you change the repository's Vite assets, build them with:

```sh
npm install --ignore-scripts
npm run build
```

Use `./vendor/bin/sail down` to stop the stack and retain the database volume.

## API overview

The local base URL is `http://localhost:8000`. Run `php artisan route:list --path=api` to inspect the registered API routes and add `-v` to see middleware.

### Public catalog

| Request | Purpose |
| --- | --- |
| `GET /api/products` | List active products. Filter by `q`, `platform`, `region`, or `edition`. |
| `GET /api/products/{slug}` | Read an active product by slug. |
| `GET /api/products/{slug}/offers` | List sellable offers. Filter by seller slug (`seller`), seller search (`q`), `currency`, `min_price_minor`, or `max_price_minor`. Send `currency` with either price bound. |

Catalog lists accept `page` and `per_page`, with 20 results by default and a maximum of 100 per page. Prices use integer minor units, such as `1999` for €19.99.

```sh
curl -fsS -H 'Accept: application/json' \
  'http://localhost:8000/api/products?platform=Steam&per_page=10'
```

### Browser sessions and accounts

The first-party frontend uses Sanctum session cookies. From the frontend, fetch `GET /sanctum/csrf-cookie` before login, registration, or password reset. Send credentials on cross-origin requests, use `Accept: application/json`, and send the URL-decoded `XSRF-TOKEN` cookie as `X-XSRF-TOKEN` on writes. Let the browser provide the `Origin` or `Referer` header.

Use the same hostname locally for the frontend and API, such as `localhost` on both ports. `FRONTEND_URL` supplies the allowed CORS origin and contributes its host and port to Sanctum's default stateful domains. If you override `SANCTUM_STATEFUL_DOMAINS`, include the frontend host and port. Use the shared parent domain for `SESSION_DOMAIN` when serving the two apps on sibling subdomains, and set `SESSION_SECURE_COOKIE=true` under HTTPS.

| Request | Purpose |
| --- | --- |
| `POST /api/register` | Register with `name`, `email`, `password`, and `password_confirmation`. Starts a session and queues a verification email. |
| `POST /api/login` | Start a session with `email` and `password`. |
| `GET /api/me` | Read the signed-in account, email verification timestamp, and `is_seller` and `is_admin` flags. |
| `GET /api/user` | Read the current user through Sanctum. |
| `POST /api/logout` | End the current session. |
| `GET /api/email/verify` | Return the unverified-email message for the signed-in account. |
| `POST /api/email/verification-notification` | Queue another verification email for the signed-in account. |
| `POST /api/forgot-password` | Request a reset link with `email`. |
| `POST /api/reset-password` | Submit `email`, `token`, `password`, and `password_confirmation`. A successful reset returns HTTP 204. |

The backend root redirects to `FRONTEND_URL`. The signed verification link opens the backend and redirects to `/email/verified` on the frontend after verification. Password reset links open `/reset-password` on the frontend with `token` and `email` query parameters.

Marketplace actions require a verified account. Buyer and seller endpoints apply ownership checks. Verified administrators can inspect records across owners through the individual resource reads (`GET /api/carts/{cart}`, `/api/orders/{order}`, `/api/sellers/{seller}`, `/api/offers/{offer}`, and `/api/seller-orders/{sellerOrder}`). Paying for an order, revealing keys, and seller operations remain owner-scoped.

### Catalog and seller management

| Request | Access and purpose |
| --- | --- |
| `GET`, `POST /api/admin/products` and `GET`, `PATCH`, `DELETE /api/admin/products/{product}` | Administrators list, create, read, update, and deactivate products. |
| `GET`, `POST /api/admin/sellers` and `GET`, `PATCH`, `DELETE /api/admin/sellers/{seller}` | Administrators manage seller profiles and archive sellers. Creating a seller requires `owner_user_id`, `display_name`, and `slug`. |
| `GET`, `POST /api/sellers/{seller}/offers` | Seller owners list and create offers. Send `product_id` and `price_minor` when creating an offer. |
| `PATCH`, `DELETE /api/offers/{offer}` | Seller owners update or archive an offer. |
| `GET /api/sellers/{seller}/orders` | Seller owners list their order groups. |

### Product key inventory

Seller owners manage stock under `/api/offers/{offer}/keys`.

| Request | Purpose |
| --- | --- |
| `GET /api/offers/{offer}/keys` | List key IDs and statuses and read total and available stock. |
| `POST /api/offers/{offer}/keys` | Add one key. Send `{"key":"YOUR-TEST-KEY"}` as JSON. |
| `POST /api/offers/{offer}/keys/import` | Upload a CSV as the multipart `file` field. |
| `DELETE /api/offers/{offer}/keys/{key}` | Deactivate an available, unassigned key. |

CSV files have a single `key` header and one key per line, up to 1,000 data lines and 1 MiB. Imports report each rejected line by number, starting with line 1 for the header.

Keys stay unique by platform after deactivation. The API encrypts stored key values with `APP_KEY` and uses `PRODUCT_KEY_HMAC_SECRET` for uniqueness fingerprints. Generate a separate 32-byte HMAC secret per inventory database, encode it as `base64:<value>`, and share it across all instances that write to that database. If you rotate `APP_KEY`, retain the old encryption keys in `APP_PREVIOUS_KEYS` until the corresponding data has been re-encrypted.

When upgrading through the platform fingerprint migration with existing inventory, pause inventory writes and keep the existing HMAC secret and encryption keys configured. If existing keys collide under the new platform rules, the migration rolls back its fingerprint updates. Reconcile the duplicates before retrying.

## Buying and delivery

1. Read the current cart with `GET /api/cart`. Set the quantity for an offer with `POST /api/cart/items` and a JSON body such as `{"offer_id":42,"quantity":1}`. Change a line with `PATCH /api/cart/items/{item}` or remove it with `DELETE /api/cart/items/{item}`.
2. Send `POST /api/checkout/quote` to quote the entire cart in one currency. The quote expires after ten minutes.
3. Send `POST /api/orders` with the returned `data.quote_token` as the JSON field `quote_token` and an `Idempotency-Key` header. Retry with the same key and token to retrieve the same order. For a changed cart, price, or stock level, request a fresh quote and use a new key. The pending order reserves keys for 15 minutes.
4. Send `POST /api/orders/{order}/payments`, then poll `GET /api/orders/{order}/payments/{payment}`. Open `data.checkout_url` when the payment status is `ready`. Stripe returns the browser to `/orders/{order}?payment={payment}&checkout=success` or `checkout=cancelled` on the frontend. Read payment and order status from the API after the redirect.
5. The verified Stripe event confirms and fulfills the order, marks its reserved keys sold, and credits seller proceeds in the same transaction. Use `GET /api/orders` to find fulfilled orders and their key IDs. Reveal a sold key as the buyer with `POST /api/orders/{order}/items/{item}/keys/{key}/reveal`. The reveal response uses `Cache-Control: no-store, private`.

## Stripe setup

Set `STRIPE_SECRET_KEY` and `STRIPE_WEBHOOK_SECRET` for the same Stripe platform and mode. Enable Connect on the test platform to exercise seller onboarding and transfers. Configure a signed snapshot webhook for platform events at `POST /api/webhooks/stripe`.

| Operation | Events |
| --- | --- |
| Checkout | `payment_intent.succeeded` |
| Refunds | `refund.created`, `refund.updated`, `refund.failed` |
| Disputes | `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.closed`, `charge.dispute.funds_withdrawn`, `charge.dispute.funds_reinstated` |
| Seller transfers | `transfer.created`, `transfer.reversed` |

For local testing with the Stripe CLI, use the listener's signing secret as `STRIPE_WEBHOOK_SECRET`. Restart the worker after changing its configuration.

```sh
stripe listen \
  --events payment_intent.succeeded,refund.created,refund.updated,refund.failed,charge.dispute.created,charge.dispute.updated,charge.dispute.closed,charge.dispute.funds_withdrawn,charge.dispute.funds_reinstated,transfer.created,transfer.reversed \
  --forward-to localhost:8000/api/webhooks/stripe
```

Keep a queue worker and the Laravel scheduler running in deployed environments. Scheduled jobs release expired reservations and close Stripe sessions whose orders have stopped accepting payment.

## Financial operations

### Captures and refunds

The `stripe_payment_captures` table records each Stripe PaymentIntent once. A populated `reconciliation_reason` flags an unused capture. Late and additional captures are queued for a full refund against their original PaymentIntent, with seller balances unaffected. Other unused captures remain available for manual reconciliation.

Each nonzero seller group posts one sale to the seller ledger. Earnings become available when fulfillment commits. Use `php artisan orders:fulfill-confirmed` to backfill fulfillment and ledger sales for previously confirmed orders.

Verified administrators can issue full or partial line refunds with `POST /api/admin/orders/{order}/refunds`. Supply an `Idempotency-Key` header and an `items` array. Each entry takes `order_item_id` and an optional `amount_minor`.

```json
{
  "items": [
    {"order_item_id": 42, "amount_minor": 500},
    {"order_item_id": 43}
  ]
}
```

Omitting `amount_minor` refunds the remaining buyer total on that line. A partial refund is allocated proportionally across the remaining line components and saved seller proceeds. Read refund status with `GET /api/admin/orders/{order}/refunds/{refund}`.

Pending and successful refunds count against the captured amount. Successful refunds post seller debits, and a later Stripe failure posts a compensating credit. Sold keys stay linked to their original order items. An unknown submission outcome continues to hold its amount. Inspect the provider record before any resubmission outside the retry window.

### Disputes

The processor records the dispute amount and withdrawal fee in their Stripe-reported currencies. It prorates an order-currency chargeback over the remaining buyer amounts and caps each seller debit at the earnings left for the sale. Stripe fees are tracked separately. A win restores the amount previously debited.

When a pending order-line refund overlaps a dispute, ledger adjustments wait for current Stripe snapshots. `GET /api/sellers/{seller}` reports `transfers_paused` for active holds, and `Seller::transfersAllowed()` excludes held sellers from transfer selection.

### Stripe Connect and seller transfers

As a verified seller owner, send `POST /api/sellers/{seller}/connect/onboarding` to get a single-use Stripe Express onboarding link in test mode. The frontend serves `/seller/{seller}/connect`. Request a fresh link on `?onboarding=refresh` and check capabilities with `GET /api/sellers/{seller}/connect` on return.

Read available funds by currency at `GET /api/sellers/{seller}/balance`. Send `amount_minor` and `currency` to `POST /api/sellers/{seller}/transfers`, list requests at `GET /api/sellers/{seller}/transfers`, and poll an individual request at `GET /api/sellers/{seller}/transfers/{transfer}`.

The ledger is debited when the request is accepted. A confirmed terminal Stripe rejection or full reversal posts a single compensating credit. Active dispute holds defer queued submissions. The scheduler retries eligible submissions using their original Stripe idempotency key. After 23 hours from the first submission attempt, unresolved transfers keep their debits and report `requires_reconciliation`. Use the local payout's `request_key` to match Stripe's `transfer_ref` metadata. A verified Stripe receipt or full reversal can still settle the original request.

### Administration and recovery

Verified administrators can use `GET /api/admin/financial/{record}` and `GET /api/admin/financial/{record}/{id}` to inspect `payments`, `events`, `captures`, `refunds`, `disputes`, `transfers`, and `audits`. Use `GET /api/admin/financial/payments/{payment}/ledger` to trace the payment that confirmed an order to its seller ledger entries. Use `POST /api/admin/financial/events/{event}/replay` to requeue a stored event. The audit feed records the actor, action, and target for reads and replay requests.

The scheduler requeues accepted webhook events left in the database inbox and scans for stalled Checkout, refund, and transfer operations. It retries eligible submissions inside the retry window using the original keys. For older operations, recovery looks up the Stripe object using the stored provider ID or original request reference. A missing or mismatched Stripe record leaves the operation unresolved and retains the debit or refund reservation. For a recovered paid Checkout Session, the worker applies the usual fulfillment checks using the original Stripe success event and capture time.

| Scheduled task | Frequency |
| --- | --- |
| Release expired inventory reservations and close stale Checkout Sessions | Every minute |
| `refunds:reverse-unused-captures` | Every five minutes |
| `disputes:reconcile` | Every five minutes |
| `transfers:submit-pending` | Every five minutes |
| Reconcile stalled Stripe operations and recover inbox events | Every five minutes |

## Testing

Sail creates a separate `testing` database with application-user grants when it initializes the MySQL volume. If you reuse a volume created without that database, create it and grant the configured MySQL user access before running tests. Run tests inside Sail so they can reach MySQL and Redis. The migration command explicitly selects the test database because Artisan does not read PHPUnit's environment settings.

```sh
./vendor/bin/sail exec -e DB_DATABASE=testing laravel.test php artisan migrate --env=testing --force
./vendor/bin/sail test
./vendor/bin/sail test --filter=CatalogTest
./vendor/bin/sail pint --test
```

[GitHub Actions](.github/workflows/ci.yml) runs PHPUnit on PHP 8.5 with MySQL 8.4 and Redis 7.

### Postman and Newman

The Postman Collection v2.1 runs against a disposable local Laravel and MySQL instance. It uses Mailpit for verification and password reset emails and a local Stripe fixture for checkout, refunds, and transfers. **Positive Tests** covers the full API. **Negative Tests** asserts expected validation, authorization, and business-rule errors.

Seed a verified test administrator and configure the local collection variables using the [Postman setup guide](postman/README.md). Run either folder in Postman Collection Runner or run the collection from the repository root with Newman after exporting the test credentials.

```sh
newman run 'postman/Eneba API.postman_collection.json' \
  --env-var "admin_email=$POSTMAN_ADMIN_EMAIL" \
  --env-var "admin_password=$POSTMAN_ADMIN_PASSWORD" \
  --env-var "stripe_webhook_secret=$STRIPE_WEBHOOK_SECRET"
```

The full Newman run passed 913 assertions across 322 collection requests. Both folders also passed independently. See the [verification results](postman/README.md#verification).

## Project structure

| Path | Contents |
| --- | --- |
| [routes/](routes/) | API routes and scheduled commands |
| [app/Http/](app/Http/) | Controllers, request validation, and JSON resources |
| [app/Services/](app/Services/) and [app/Jobs/](app/Jobs/) | Marketplace transactions, Stripe integrations, queue jobs, and recovery |
| [app/Models/](app/Models/) and [app/Policies/](app/Policies/) | Eloquent models and owner-scoped authorization |
| [database/](database/) | Schema migrations, factories, and seeders |
| [tests/](tests/) | PHPUnit feature and unit tests |
| [docs/openapi.yaml](docs/openapi.yaml) | OpenAPI 3.1 contract for the marketplace API |
| [postman/](postman/) | Importable Postman collection and local test setup guide |
