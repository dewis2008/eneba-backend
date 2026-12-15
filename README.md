# Eneba Backend

A Laravel 13 API for the Eneba Internship Assignment 2027. Buyers browse a digital game catalog, compare offers from independent sellers, pay through Stripe Checkout in test mode, and reveal their purchased keys. Sellers are catalog records with offers and stock.

[OpenAPI specification](docs/openapi.yaml) · [Postman collection and setup](postman/README.md)

## Local setup

Install PHP 8.5, Composer, Docker, and Docker Compose. Sail runs PHP 8.5, MySQL 8.4, Redis, and Mailpit.

```sh
composer install
cp .env.example .env
php artisan key:generate
```

Set `PRODUCT_KEY_HMAC_SECRET` in `.env` to an independent 32-byte secret. Keep both this value and `APP_KEY` with the database so fingerprints and encrypted keys remain usable.

```sh
php -r 'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;'
```

The example environment serves the API at `http://localhost:8000`, expects the frontend at `http://localhost:5173`, and reserves port 5174 for the backend's Vite server.

```sh
./vendor/bin/sail up -d --wait
./vendor/bin/sail artisan migrate --seed
curl -fsS -H 'Accept: application/json' http://localhost:8000/up
```

The seeders create eight games, three independent sellers, three competing EUR offers per game, encrypted demo stock, and three homepage content blocks. The demo keys cannot be redeemed. Rerunning the seeders keeps existing key assignments intact.

Run the worker and scheduler in separate terminals. The worker sends account emails and processes Stripe operations. Read local account emails in [Mailpit](http://localhost:8025).

```sh
./vendor/bin/sail artisan queue:work
./vendor/bin/sail artisan schedule:work
```

## Buyer API

The [OpenAPI specification](docs/openapi.yaml) lists routes, response shapes, and validation rules.

- `GET /api/products` lists public games. Use `q` for name and slug search, along with `platform`, `region`, or `edition`. Results are alphabetical and paginated.
- `GET /api/products/{slug}/offers` lists sellable offers. Filter by seller, currency, and price bounds. Pass `currency` with `min_price_minor` or `max_price_minor`. Offers are ordered by currency, price, and ID.
- Accounts support registration, login, logout, email verification, and password reset. The browser first fetches `GET /sanctum/csrf-cookie`, then sends cookies and the URL-decoded `XSRF-TOKEN` in `X-XSRF-TOKEN` on writes. Use the same hostname locally for the API and frontend. Marketplace writes and order history require a verified account.

### Buying and delivery

1. Set a cart line with `POST /api/cart/items` and a JSON body such as `{"offer_id":42,"quantity":1}`.
2. Send `POST /api/checkout/quote` for a single-currency quote, valid for ten minutes. Prices are integer minor units with a separate currency.
3. Send `POST /api/orders` with the returned `quote_token` and an `Idempotency-Key` header. The order reserves keys in a transaction for 15 minutes. A retry with the same token and header returns the same order. Request a fresh quote and use a new header if the cart, price, or stock changes.
4. Send `POST /api/orders/{order}/payments` and poll `GET /api/orders/{order}/payments/{payment}`. Open `data.checkout_url` when available. A declined card can retry on its open Checkout Session. After returning from Stripe, read the payment and order status from the API.
5. The verified success event confirms payment and marks reserved keys sold in the same transaction. Read key IDs from `GET /api/orders`. The order owner can call `POST /api/orders/{order}/items/{item}/keys/{key}/reveal`. Plaintext is returned only by that route, with `Cache-Control: no-store, private`.

## Stripe test mode and deployment

Set `STRIPE_SECRET_KEY` to a test key and `STRIPE_WEBHOOK_SECRET` to the signing secret for the corresponding endpoint. Configure Stripe to send signed `payment_intent.succeeded` and `payment_intent.payment_failed` events. For local Stripe CLI forwarding, use the listener's signing secret, then restart the worker.

```sh
stripe listen \
  --events payment_intent.succeeded,payment_intent.payment_failed \
  --forward-to localhost:8000/api/webhooks/stripe
```

Run the Laravel worker and scheduler alongside the HTTP service. Use HTTPS, `APP_DEBUG=false`, and `SESSION_SECURE_COOKIE=true` when deployed. Set `FRONTEND_URL` to the actual origin and configure a shared cookie domain for sibling API and frontend subdomains.

The scheduler releases expired stock and closes stale Checkout Sessions every minute. Every five minutes it scans for stalled Checkout operations and accepted webhook events that need processing. Eligible late or additional captures and captures whose reservations were lost are reversed against the original Stripe intent. The worker uses a stable idempotency key and switches to receipt lookup after the safe retry window. `review` means a capture arrived that could not fulfill the order.

### Upgrading from the previous schema

For the previous fully migrated release, back up the database, stop application writes and scheduled work, and drain the old queue before upgrading the code and running `php artisan migrate`. The upgrade retains buyer accounts, catalog, orders, stock, payments, and the original references for automatic reversals. It removes the previous management columns and tables. Restore the backup to roll back that schema upgrade. Keep `APP_KEY` and `PRODUCT_KEY_HMAC_SECRET` when carrying existing stock forward. Use the demo seeders on a separate local or test database.

## Testing

Sail initializes a separate MySQL database named `testing` on a fresh volume. If reusing a volume without it, create it and grant the Sail user access before running tests.

```sh
./vendor/bin/sail exec -e DB_DATABASE=testing laravel.test php artisan migrate --env=testing --force
./vendor/bin/sail test
./vendor/bin/sail pint --test
./vendor/bin/sail artisan route:list --path=api
./vendor/bin/sail artisan schedule:list
```

[CI](.github/workflows/ci.yml) runs migrations, seeders, Pint, and PHPUnit with PHP 8.5, MySQL 8.4, and Redis. The [Postman smoke tests](postman/README.md) exercise the HTTP flow against seeded data.

## Assignment gaps

- Homepage content is seeded in `homepage_blocks`. The API and frontend still need to serve and render dynamic blocks.
- The product listing still needs price-range filtering and selectable sorting. The offer listing already supports price bounds and price ordering.
- Search currently matches literal text in product names and slugs. Typo tolerance remains open.
