# Eneba API Postman tests

Import [Eneba API.postman_collection.json](Eneba%20API.postman_collection.json) with **Import → File** in Postman. The collection contains two independently runnable folders. Both create their own buyer, seller, catalog records, and checkout data using a unique run identifier.

- **Positive Tests** covers the public catalog, account lifecycle, seller inventory, checkout and key delivery, and Stripe financial operations.
- **Negative Tests** prepares its own records, then checks validation, session and ownership rules, and checkout, refund, and transfer conflicts. An expected error counts as a passing request.

## Start a disposable local environment

Run the setup below from the repository root in a Bash-compatible shell. It uses host PHP and the MySQL service from Sail. The Sail MySQL account must be able to create databases whose names start with `testing`. Sail grants that permission when it initializes a fresh MySQL volume. MySQL must be reachable at `127.0.0.1:3306`. Install Composer dependencies first.

1. Start a dedicated Mailpit instance on loopback. Keep this terminal available for the API process.

   ```sh
   docker run --rm -d --name eneba-postman-mailpit \
     -p 127.0.0.1:8788:8025 -p 127.0.0.1:8789:1025 axllent/mailpit:v1.30
   ```

2. Create the isolated database and seed a verified administrator. The default Laravel seeder creates a regular user and is unnecessary for this collection. The script prints credentials for the disposable test environment.

   <!-- local-environment -->
   ```sh
   set -eu
   export APP_ENV=testing APP_DEBUG=false APP_URL=http://127.0.0.1:8787
   export FRONTEND_URL=http://127.0.0.1:5173 SANCTUM_STATEFUL_DOMAINS=127.0.0.1:5173
   export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_URL=
   export DB_USERNAME=sail DB_PASSWORD=password
   export DB_DATABASE="testing_postman_$(php -r 'echo bin2hex(random_bytes(5));')"
   export SESSION_DRIVER=database SESSION_COOKIE=eneba-postman-session SESSION_DOMAIN=null SESSION_SECURE_COOKIE=false
   export CACHE_STORE=database QUEUE_CONNECTION=sync MAIL_MAILER=smtp MAIL_SCHEME=smtp MAIL_URL=null
   export MAIL_HOST=127.0.0.1 MAIL_PORT=8789 MAIL_USERNAME=null MAIL_PASSWORD=null
   export APP_KEY="$(php -r 'echo "base64:",base64_encode(random_bytes(32));')"
   export PRODUCT_KEY_HMAC_SECRET="$(php -r 'echo "base64:",base64_encode(random_bytes(32));')"
   export STRIPE_SECRET_KEY="$(php -r 'echo "sk_test_postman_",bin2hex(random_bytes(20));')"
   export STRIPE_WEBHOOK_SECRET="$(php -r 'echo "whsec_",bin2hex(random_bytes(32));')"
   export POSTMAN_ADMIN_EMAIL="admin-$(php -r 'echo bin2hex(random_bytes(6));')@example.test"
   export POSTMAN_ADMIN_PASSWORD="$(php -r 'echo bin2hex(random_bytes(18));')"

   php -r '
       require "vendor/autoload.php";
       $app = require "bootstrap/app.php";
       $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
       $name = getenv("DB_DATABASE");
       if (!$app->environment("testing") || !preg_match("/^testing_postman_[0-9a-f]{10}$/D", $name)) {
           throw new RuntimeException("Expected a disposable Postman database.");
       }
       $app["config"]->set("database.connections.mysql.database", "testing");
       $app["db"]->purge("mysql");
       $app["db"]->connection("mysql")->statement("CREATE DATABASE ".chr(96).$name.chr(96));
   '
   php artisan migrate --env=testing --force --no-interaction
   php artisan tinker --execute='$user = new \App\Models\User; $user->forceFill(["name" => "Postman Admin", "email" => getenv("POSTMAN_ADMIN_EMAIL"), "email_verified_at" => now(), "password" => getenv("POSTMAN_ADMIN_PASSWORD"), "is_admin" => true])->save();'
   printf 'Database: %s\nadmin_email: %s\nadmin_password: %s\nstripe_webhook_secret: %s\n' \
     "$DB_DATABASE" "$POSTMAN_ADMIN_EMAIL" "$POSTMAN_ADMIN_PASSWORD" "$STRIPE_WEBHOOK_SECRET"
   ```

3. Save the PHP block below as an absolute temporary file path, such as `/tmp/eneba-postman-stripe.php`. It implements the Stripe SDK transport only for the disposable API process. Laravel still executes the real routes, requests, policies, persistence, queue jobs, and signed webhook processing. The fake Checkout URL carries the Stripe request reference so Postman can emit a matching simulated capture. Mailpit supplies real application-generated verification links and reset tokens.

   <!-- stripe-fixture -->
   ```php
   <?php

   if (getenv('APP_ENV') !== 'testing'
       || !preg_match('/^testing_postman_[0-9a-f]{10}$/D', (string) getenv('DB_DATABASE'))
       || !str_starts_with((string) getenv('STRIPE_SECRET_KEY'), 'sk_test_postman_')) {
       http_response_code(503);
       exit('The Postman fixture requires a disposable local testing process.');
   }

   require_once dirname($_SERVER['DOCUMENT_ROOT']).'/vendor/autoload.php';
   header('X-Eneba-Postman-Fixture: 1');

   // Advance the clock only for the controlled expiration request in Negative Tests.
   if (($_SERVER['HTTP_X_ENEBA_POSTMAN_CLOCK'] ?? null) === 'expired-quote') {
       \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::now()->addMinutes(11));
   }

   \Stripe\ApiRequestor::setHttpClient(new class implements \Stripe\HttpClient\ClientInterface
   {
       public function request($method, $url, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
       {
           $path = parse_url($url, PHP_URL_PATH);
           $method = strtoupper($method);
           $suffix = bin2hex(random_bytes(8));

           $body = match (true) {
               $method === 'POST' && $path === '/v1/checkout/sessions' => [
                   'object' => 'checkout.session',
                   'id' => 'cs_test_'.$suffix,
                   'status' => 'open',
                   'payment_status' => 'unpaid',
                   'url' => 'https://checkout.stripe.test/session?'.http_build_query($params['metadata']),
               ],
               $method === 'POST' && $path === '/v1/accounts' => [
                   'object' => 'account',
                   'id' => 'acct_'.$suffix,
               ],
               $method === 'GET' && str_starts_with($path, '/v1/accounts/acct_') => [
                   'object' => 'account',
                   'id' => basename($path),
                   'details_submitted' => true,
                   'capabilities' => ['transfers' => 'active'],
                   'payouts_enabled' => true,
               ],
               $method === 'POST' && $path === '/v1/account_links' => [
                   'object' => 'account_link',
                   'url' => 'https://connect.stripe.test/onboarding/'.$suffix,
                   'expires_at' => time() + 300,
               ],
               $method === 'POST' && $path === '/v1/transfers' => [
                   'object' => 'transfer',
                   'id' => 'tr_'.$suffix,
                   'livemode' => false,
                   'amount' => (int) $params['amount'],
                   'currency' => $params['currency'],
                   'destination' => $params['destination'],
                   'metadata' => $params['metadata'],
                   'reversed' => false,
                   'amount_reversed' => 0,
               ],
               $method === 'POST' && $path === '/v1/refunds' => [
                   'object' => 'refund',
                   'id' => 're_'.$suffix,
                   'payment_intent' => $params['payment_intent'],
                   'status' => 'succeeded',
                   'amount' => (int) $params['amount'],
                   'currency' => 'eur',
                   'metadata' => $params['metadata'],
               ],
               default => throw new \RuntimeException("Unexpected Stripe fixture request: $method $path"),
           };

           return [json_encode($body, JSON_THROW_ON_ERROR), 200, []];
       }
   });
   ```

4. In the shell with the exported settings, start the API. Run Newman or use Postman in a separate terminal or window. Both top-level folders check the fixture header before sending writes.

   ```sh
   php -d auto_prepend_file=/tmp/eneba-postman-stripe.php -S 127.0.0.1:8787 -t public
   ```

## Configure and run

Set these variables in the imported collection or a local Postman environment. Keep the password and signing secret as local values.

| Variable | Value |
| --- | --- |
| `base_url` | `http://127.0.0.1:8787` |
| `frontend_origin` | `http://127.0.0.1:5173` |
| `mailpit_url` | `http://127.0.0.1:8788` |
| `session_cookie_name` | `eneba-postman-session` |
| `admin_email` | Value printed during database setup |
| `admin_password` | Value printed during database setup |
| `stripe_webhook_secret` | Value printed during database setup |

Select the collection or either top-level folder and click **Run**. Use one iteration and keep the saved request order. Use the Postman desktop app or a desktop agent for loopback requests. For Newman, install it with `npm install -g newman`, then run:

```sh
newman run 'postman/Eneba API.postman_collection.json' \
  --env-var "admin_email=$POSTMAN_ADMIN_EMAIL" \
  --env-var "admin_password=$POSTMAN_ADMIN_PASSWORD" \
  --env-var "stripe_webhook_secret=$STRIPE_WEBHOOK_SECRET"
```

The Newman shell needs the printed values or equivalent exported variables. Add `--folder 'Positive Tests'` or `--folder 'Negative Tests'` to run a single folder.

The collection captures Laravel's session cookie and decoded CSRF cookie for each actor. This API has browser login and no token-issuance endpoint. Requests use the stateful Sanctum origin and keep the test sessions separate. A login password or signed URL stays within the local run. Mailpit message lookups follow completed synchronous email sends, and payment, transfer, and refund status checks follow completed synchronous queue jobs.

Laravel rate limits some account endpoints per client. Before immediately repeating a run, run `php artisan cache:clear --env=testing` in the same disposable environment. Keep the collection runs sequential. Afterward, stop the test API and Mailpit (`docker stop eneba-postman-mailpit`). Drop only the printed disposable database when finished. The collection clears its cart when applicable, deactivates unused keys, archives its offers and sellers, deactivates its products, and ends its sessions. Laravel retains historical orders, payments, sold keys, audits, and accounts until the disposable database is dropped.

## Verification

The collection passed the [Postman Collection v2.1 JSON Schema](https://schema.getpostman.com/json/collection/v2.1.0/collection.json). Positive coverage matched all 96 registered application method and path pairs, including Laravel’s implicit `HEAD` routes. The counts below are collection requests. Newman also makes Mailpit calls to retrieve signed links and reset tokens.

| Newman 6.2.3 run | Requests | Passing assertions | Failures |
| --- | ---: | ---: | ---: |
| Both folders | 322 | 913 | 0 |
| Positive Tests alone | 142 | 422 | 0 |
| Negative Tests alone | 180 | 491 | 0 |

## Findings

- **Transfer validation fixed.** `POST /api/sellers/{seller}/transfers` returns HTTP 422 with an `amount_minor` validation error for JSON booleans and fractional amounts. PHPUnit checks that these requests leave the seller balance intact and never queue a transfer. The collection includes a boolean amount paired with a valid currency. [Transfer request rules](../app/Http/Requests/StoreSellerTransferRequest.php), [transfer regression test](../tests/Feature/StripeSellerTransferTest.php).
- **Health response contract fixed.** OpenAPI documents both the JSON status and the HTML status page for `GET /up`. [OpenAPI specification](../docs/openapi.yaml).
