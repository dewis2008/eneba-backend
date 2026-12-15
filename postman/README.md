# Eneba Buyer API collection

Import [Eneba API.postman_collection.json](Eneba%20API.postman_collection.json). Start the API and seed the catalog using the [local setup](../README.md#local-setup). Set `base_url` to the API and `frontend_origin` to the configured browser origin, using the same hostname in both values. Keep the cookie jar enabled so the requests can carry a session and CSRF token.

- **Public catalog** checks homepage block order, typo search, price sorting and bounds, pagination validation, product details, and seller offers.
- **Buyer purchase smoke** creates a demo account, uses the session immediately, reserves stock, and pays with the built-in simulator. It retries the order and payment, reads the receipt and assigned key ID, reveals the key, and checks sign-out and sign-in. Start with a fresh cookie jar or sign out before running. Each successful run uses one seeded key.

Run the full collection locally with the Postman CLI:

```sh
postman collection run 'postman/Eneba API.postman_collection.json' --no-report-events
```

Add `-i 'Public catalog'` or `-i 'Buyer purchase smoke'` to run a single folder. If the API uses different ports, pass the values with `--env-var`:

```sh
postman collection run 'postman/Eneba API.postman_collection.json' --no-report-events \
  --env-var 'base_url=http://localhost:8001' \
  --env-var 'frontend_origin=http://localhost:5173'
```

The collection can also run with Newman:

```sh
newman run 'postman/Eneba API.postman_collection.json' --folder 'Public catalog'
newman run 'postman/Eneba API.postman_collection.json' --folder 'Buyer purchase smoke'
```
