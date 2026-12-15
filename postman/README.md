# Eneba Buyer API collection

Import [Eneba API.postman_collection.json](Eneba%20API.postman_collection.json) and use a seeded local database. Follow the [local setup](../README.md#local-setup) to start the API and seed products, sellers, and stock.

Set `base_url` and `frontend_origin` to your local API and storefront origins. Use the same hostname in both values. The collection expects Postman's cookie jar and automatically forwards Laravel's latest CSRF token.

## Public catalog and checkout smoke

Run **Public catalog** for registration-free catalog checks. For **Buyer checkout smoke**, register and verify a local buyer with an empty cart, then set the `buyer_email` and `buyer_password` collection variables. The smoke folder logs in, quotes the cart, reserves an order, retries with the same idempotency key, and checks the order history. Each run reserves a demo key until the order expires or is paid.

Run the public checks from a terminal with Newman.

```sh
newman run 'postman/Eneba API.postman_collection.json' --folder 'Public catalog'
```

The buyer folder also accepts a local Postman environment JSON containing `buyer_email` and `buyer_password`. Keep that file outside the repository.

```sh
newman run 'postman/Eneba API.postman_collection.json' \
  --folder 'Buyer checkout smoke' --environment /path/to/local.postman_environment.json
```

## Account and Stripe requests

Send requests in **Account workflows** individually. Start with a fresh `new_email` and `new_password`. Use Mailpit to open the verification link and to read the password reset token. Set `reset_token` and choose a new password before sending the reset request.

For **Stripe Checkout and delivery**, finish the buyer smoke folder in Postman and keep its session cookies and order ID. Enable test-mode Stripe and the queue worker as described in the [Stripe setup](../README.md#stripe-test-mode-and-deployment). Start Checkout, poll until `checkout_url` is available, and complete payment in a browser with a Stripe test card. Then poll the payment, find the fulfilled order's key IDs, and reveal a key. The unsigned webhook check requires Stripe configuration.
