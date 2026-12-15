# Eneba Backend

A Laravel 13 API for the Eneba Internship Assignment 2027. Buyers browse a digital game catalog, compare offers from independent sellers, complete a simulated payment, and reveal their purchased keys. Sellers are catalog records with offers and stock.

[OpenAPI specification](docs/openapi.yaml) · [Postman collection](postman/Eneba%20API.postman_collection.json) · [Smoke test setup](postman/README.md)

## Local setup

Install PHP 8.5, Composer, Docker, and Docker Compose. Sail runs PHP 8.5, MySQL 8.4, and Redis.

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
curl -fsS -H 'Accept: application/json' http://localhost:8000/api/homepage
```

The seeders create eight games, three independent sellers, three competing EUR offers per game, encrypted demo stock, and three homepage content blocks. The demo keys cannot be redeemed. Rerunning the seeders keeps existing key assignments intact.

Run the scheduler to return expired reservations to stock. The default database queue also needs a worker for the scheduled expiry job.

```sh
./vendor/bin/sail artisan schedule:work
./vendor/bin/sail artisan queue:work
```

## Buyer API

The [OpenAPI specification](docs/openapi.yaml) lists routes, response shapes, and validation rules.

- `GET /api/homepage` returns the configured blocks in display order. Each block contains its `slug`, `title`, `description`, `position`, and active `products` in the configured order. Homepage prices use EUR.
- `GET /api/products` accepts `platform`, `region`, `edition`, and `q`. Search matches names and slugs case-insensitively. Exact and partial results precede one-edit typos, including missing letters and adjacent swaps. The selected sort then applies within each group. Without a search term, the default is alphabetical.
- Set `sort` to `name_asc`, `name_desc`, `price_asc`, or `price_desc`. `price_minor` is the cheapest sellable offer in `currency` (defaults to EUR). `min_price_minor` and `max_price_minor` are inclusive and apply before pagination. Products without a sellable offer in that currency show a null price, sort last for price sorts, and are excluded by price bounds.
- `GET /api/products/{slug}/offers` lists sellable offers from competing sellers. Offer-level price bounds require an explicit currency.
- Catalog, offer, and order lists accept `page` from 1 to 1000 and `per_page` from 1 to 100. The default page size is 20.
- Registration and sign-in start sessions with immediate access to the cart, checkout, and order history. Fetch `GET /sanctum/csrf-cookie` first. Send cookies and the URL-decoded `XSRF-TOKEN` in `X-XSRF-TOKEN` on writes. Use the same hostname locally for the API and frontend.

### Buying and delivery

1. Set a cart line with `POST /api/cart/items` and a JSON body such as `{"offer_id":42,"quantity":1}`.
2. Send `POST /api/checkout/quote` for a single-currency quote, valid for ten minutes. Prices are integer minor units with a separate currency.
3. Send `POST /api/orders` with the returned `quote_token` and an `Idempotency-Key` header. The order reserves keys in a transaction for 15 minutes. A retry with the same token and header returns the same order. Request a fresh quote and use a new header if the cart, price, or stock changes.
4. Send `POST /api/orders/{order}/payments` with the buyer's session and CSRF token. A new payment returns HTTP 200 with `data.status` set to `paid` and `data.provider` set to `simulated`. The order and key assignments are committed together. Retrying returns the same payment. An expired or incomplete reservation returns HTTP 409.
5. Refresh `GET /api/orders` to find the assigned key IDs. Reveal a key with `POST /api/orders/{order}/items/{item}/keys/{key}/reveal`. Only the order owner can reveal it. The response sends `Cache-Control: no-store, private`.

### Frontend integration

Render homepage sections from the API blocks and use their supplied product order. Send sorting, search, price bounds, currency, and pagination to the catalog API. Treat `price_minor: null` as unavailable in the selected currency.

Route a successful payment directly to order history or the order confirmation screen. The payment POST completes synchronously with a receipt. `GET /api/orders/{order}/payments/{payment}` can retrieve that receipt later. The compatibility field `checkout_url` is always null. A new account can start checkout immediately after registration.

### Upgrading an existing installation

Back up the database, stop the scheduler, and drain the old queue before switching versions. Run `php artisan migrate` with the existing database, `APP_KEY`, and `PRODUCT_KEY_HMAC_SECRET` so accounts, orders, and delivered keys remain usable. Keep the previous checkout for rolling back migrations from its release.

New databases omit the retired Stripe and account recovery tables and columns. The migration cleanup preserves those tables and columns in existing databases. Historical receipts still expose their original provider. New payments are simulated locally.

### Deployment

Run the scheduler and its queue worker alongside the API. On a public demo, use HTTPS, set `APP_DEBUG=false` and `SESSION_SECURE_COOKIE=true`, and set `FRONTEND_URL` to the storefront origin. A shared cookie domain can be used for sibling frontend and API subdomains. A deployment proxy can also serve the API and frontend under the same site.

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

## Assignment submission

Connect the React storefront to the API, verify the full buyer flow at the public demo URL, and submit the GitHub project links, the public URL, and the full agent conversation in Markdown or as a chat link, as required by the assignment.
