<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Local setup

Install PHP 8.5, Composer, and Docker with the Compose plugin. From a fresh clone, run:

```sh
composer install
cp .env.example .env
php artisan key:generate
```

Set these values in `.env` for Laravel Sail:

```dotenv
APP_URL=http://localhost:8000
APP_PORT=8000
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=laravel
DB_USERNAME=sail
DB_PASSWORD=password
REDIS_HOST=redis
REDIS_PORT=6379
```

Start the containers, run migrations, and check the health endpoint:

```sh
./vendor/bin/sail up -d --wait
./vendor/bin/sail artisan migrate
curl --fail --silent --show-error --output /dev/null --write-out '%{http_code}\n' http://localhost:8000/up
```

The health endpoint should return HTTP 200. Run the tests inside Sail to use the Compose MySQL and Redis services. Sail creates the separate `testing` database when it initializes the MySQL volume.

```sh
./vendor/bin/sail exec -e DB_DATABASE=testing laravel.test php artisan migrate --env=testing --force
./vendor/bin/sail test
```

## Accounts

The example configuration accepts browser requests from `http://localhost:5173` to the API at `http://localhost:8000`. Keep the frontend and API on the same site, and use the same hostname locally. Fetch `GET /sanctum/csrf-cookie` before submitting session requests. Include credentials in cross-origin requests, send the decoded `XSRF-TOKEN` cookie in the `X-XSRF-TOKEN` header for writes, and send `Accept: application/json`. The browser supplies the `Origin` or `Referer` header for Sanctum. When using separate subdomains, set `SESSION_DOMAIN` to the shared parent domain. Set `SESSION_SECURE_COOKIE=true` when serving the API over HTTPS.

| Request | Purpose |
| --- | --- |
| `POST /api/register` | Register with `name`, `email`, `password`, and `password_confirmation`. Starts a session and sends a signed verification link. |
| `POST /api/login` | Start a session with `email` and `password`. |
| `GET /api/me` | Read the signed-in account, verification timestamp, and seller and administrator flags. |
| `POST /api/logout` | End the current session. |
| `GET /api/email/verify` | Return the unverified-email message for the signed-in account. |
| `POST /api/email/verification-notification` | Resend the verification link for the signed-in account. |
| `POST /api/forgot-password` | Request a reset link with `email`. The link opens the frontend password reset page. |
| `POST /api/reset-password` | Reset with `email`, `token`, `password`, and `password_confirmation`. |

Set `FRONTEND_URL` to the frontend base URL in each environment. Laravel uses its origin to authorize credentialed CORS and includes its host and port in Sanctum's default stateful domains. If you set `SANCTUM_STATEFUL_DOMAINS` explicitly, include the frontend host and port there. The email link opens `/reset-password` on that frontend with `token` and `email` query parameters. The frontend submits those values with the new password to the backend and receives HTTP 204 on success.

The backend root redirects to `FRONTEND_URL`. When a user opens a signed email verification link in a browser, the backend verifies the email and redirects to `/email/verified` on the frontend. The frontend serves that page.

Verified users can read their own carts and orders at `/api/carts/{id}` and `/api/orders/{id}`. Seller owners can also read their seller profiles, offers, and seller orders at `/api/sellers/{id}`, `/api/offers/{id}`, and `/api/seller-orders/{id}`. Verified administrators can read across owners.

Sail runs Mailpit at [localhost:8025](http://localhost:8025). The example environment uses the database queue and sends mail to `mailpit:1025` via SMTP. Run `./vendor/bin/sail artisan queue:work --tries=3 --backoff=10` to process and retry verification and password reset emails. If you already have a local `.env`, set `QUEUE_CONNECTION=database`, `MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`, and `MAIL_PORT=1025`. Run a worker with an asynchronous queue in each deployed environment.

## Product key inventory

Set `PRODUCT_KEY_HMAC_SECRET` to an independent, stable secret of 32 random bytes, encoded as `base64:<value>`. Generate it once for each inventory database and use the same value across all instances that write to that database. Keep it separate from `APP_KEY`, which Laravel uses to encrypt stored key values. If you rotate `APP_KEY`, retain the old encryption keys in `APP_PREVIOUS_KEYS` until the corresponding data has been re-encrypted.

When upgrading an installation with existing inventory, pause inventory writes while migrating and keep its existing HMAC secret and encryption keys configured. The migration recomputes fingerprints for existing keys. If two existing keys now match on the same platform, the fingerprint updates roll back so the duplicate can be reconciled before retrying.

Verified seller owners can add a key with `POST /api/offers/{offer}/keys` by sending `key` in the request body. They can also import a multipart `file` with `POST /api/offers/{offer}/keys/import`. CSV files have a single `key` header and one key per line, with a limit of 1,000 data lines and 1 MiB. Imports report each rejected line by number, counting the header as line 1.

Use `GET /api/offers/{offer}/keys` to see key IDs, statuses, and total and available stock. Use `DELETE /api/offers/{offer}/keys/{key}` to deactivate an available, unassigned key. Keys stay unique by platform even after deactivation. Inventory and the catalog use the same platform comparison rules.

## Checkout reservations

The checkout API quotes the whole cart and supports one currency per order. A quote expires after ten minutes. Pending orders reserve keys for 15 minutes. Run the Laravel scheduler and a queue worker so expired orders release their keys. For local Sail, run `./vendor/bin/sail artisan schedule:work` alongside the queue worker.

## Stripe Checkout

Set `STRIPE_SECRET_KEY` and `STRIPE_WEBHOOK_SECRET` for the same Stripe environment. Subscribe a snapshot webhook to `payment_intent.succeeded` at `POST /api/webhooks/stripe`. For local testing, forward that event with `stripe listen --events payment_intent.succeeded --forward-to localhost:8000/api/webhooks/stripe` and use the listener's signing secret. Run the queue worker and scheduler.

As the buyer, send `POST /api/orders/{order}/payments`, then poll `GET /api/orders/{order}/payments/{payment}` for a Checkout URL. Stripe's browser redirect is informational. The verified webhook confirms and fulfills the order, marks its reserved keys sold, and credits each seller's saved proceeds in the same transaction. Stripe sessions can outlast the 15-minute order reservation, so a scheduled job also closes sessions whose orders no longer accept payment.

The `stripe_payment_captures` table records each Stripe PaymentIntent once. A populated `reconciliation_reason` flags an unused capture. Late and additional captures are queued for a full refund against their own PaymentIntent without changing seller balances. Other unused captures remain available for manual reconciliation.

Each nonzero seller group posts one sale to the seller ledger. Earnings become available when fulfillment commits. For orders confirmed before this release, run `php artisan orders:fulfill-confirmed` to fulfill them and post their sales.

## Refunds

Verified administrators can issue a refund with `POST /api/admin/orders/{order}/refunds` and an `Idempotency-Key` header. Send each `order_item_id` with an optional `amount_minor`. Omitting the amount refunds the remaining buyer total on that line. A partial amount is allocated proportionally across the remaining line components and saved seller proceeds. Refund status is available at `GET /api/admin/orders/{order}/refunds/{refund}`.

Subscribe the Stripe webhook to `refund.created`, `refund.updated`, and `refund.failed` alongside the payment events. Pending and successful refunds count against the captured amount. Successful refunds post seller debits, and a later Stripe failure posts a compensating credit. Sold keys remain linked to their original order items.

The scheduler also runs `refunds:reverse-unused-captures` to pick up previously recorded late or additional captures. A refund with an unknown submission outcome continues to hold its amount. Once the Stripe retry window has passed, inspect the provider record before any resubmission.

## Stripe disputes

Subscribe the signed Stripe webhook to `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.closed`, `charge.dispute.funds_withdrawn`, and `charge.dispute.funds_reinstated`. The processor records the amount and the withdrawal fee in their Stripe-reported currencies. It prorates an order-currency chargeback over the remaining buyer amounts and caps each seller debit at the earnings left for that sale. The Stripe fee is tracked separately. A win restores the amount previously debited.

When a pending order-line refund overlaps a dispute, the refund and dispute ledger adjustments wait for current Stripe snapshots. `GET /api/sellers/{seller}` reports `transfers_paused` for active holds. The transfer selector can use `Seller::transfersAllowed()` to exclude held sellers. The scheduled `disputes:reconcile` command retries unresolved overlaps.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Stripe Connect and seller transfers

Enable Connect on the Stripe test platform and configure `STRIPE_SECRET_KEY` and `STRIPE_WEBHOOK_SECRET` for that platform. Add `transfer.created` and `transfer.reversed` to the platform's signed snapshot webhook at `POST /api/webhooks/stripe`. Run the queue worker and scheduler.

As a verified seller owner, send `POST /api/sellers/{seller}/connect/onboarding` and open the returned single-use Stripe URL. Configure `FRONTEND_URL` to serve `/seller/{seller}/connect`. On `?onboarding=refresh`, request a fresh link. On return, use `GET /api/sellers/{seller}/connect` to check the account's transfer capability.

Use `GET /api/sellers/{seller}/balance` for the available balance by currency. Send an amount in minor units and a currency to `POST /api/sellers/{seller}/transfers`, then poll the returned ID at `GET /api/sellers/{seller}/transfers/{transfer}`. The ledger is debited when the request is accepted. A confirmed terminal Stripe rejection or full reversal posts a single compensating credit. Active dispute holds defer queued submissions.

The scheduled `transfers:submit-pending` command retries pending submissions with the original Stripe idempotency key. After 23 hours from the first submission attempt, unresolved requests keep their debits and report `requires_reconciliation`. Reconcile these against the Stripe platform using the local payout's `request_key` in Stripe's `transfer_ref` metadata. A verified Stripe receipt or full reversal can still settle the original request.

## Financial administration and recovery

Verified administrators can list or inspect payments, events, captures, refunds, disputes, transfers, and audit entries under `/api/admin/financial`. Use `GET /api/admin/financial/payments/{payment}/ledger` to trace the payment that confirmed an order to the seller ledger entries for that order. Use `POST /api/admin/financial/events/{event}/replay` to queue a stored event again. The audit feed records the actor, action, and target for reads and replay requests.

Run the scheduler and a queue worker. The scheduler requeues accepted Stripe events left in the database inbox and scans for stalled Checkout, refund, and transfer operations. It retries eligible submissions with their existing keys inside the retry window. For older requests it reads Stripe using the stored provider ID or original request reference. A missing or mismatched Stripe record leaves the operation unresolved for administrator review and retains any ledger debit or refund reservation. If a recovered Checkout Session is paid, the worker uses Stripe's original success event and capture time to apply the usual fulfillment checks.
