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

From the same origin as the API, fetch `GET /sanctum/csrf-cookie` before submitting session requests. Send cookies, the decoded `XSRF-TOKEN` cookie in the `X-XSRF-TOKEN` header for writes, and `Accept: application/json`. Send an `Origin` or `Referer` header on protected `/api` requests.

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

Set `FRONTEND_URL` to the frontend base URL in each environment. The email link opens `/reset-password` on that frontend with `token` and `email` query parameters. The frontend submits those values with the new password to the backend and receives HTTP 204 on success.

The backend root redirects to `FRONTEND_URL`. When a user opens a signed email verification link in a browser, the backend verifies the email and redirects to `/email/verified` on the frontend. The frontend serves that page.

Verified users can read their own carts and orders at `/api/carts/{id}` and `/api/orders/{id}`. Seller owners can also read their seller profiles, offers, and seller orders at `/api/sellers/{id}`, `/api/offers/{id}`, and `/api/seller-orders/{id}`. Verified administrators can read across owners.

Sail runs Mailpit at [localhost:8025](http://localhost:8025). The example environment routes mail to `mailpit:1025` via SMTP. If you already have a local `.env`, set `MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`, and `MAIL_PORT=1025` to see verification and reset emails in the inbox.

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
