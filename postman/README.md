# Eneba Buyer API collection

Import [Eneba API.postman_collection.json](Eneba%20API.postman_collection.json). Start the API and seed the catalog using the [local setup](../README.md#local-setup). Set `base_url` to the API and `frontend_origin` to the configured browser origin, using the same hostname in both values. Keep the cookie jar enabled so the requests can carry a session and CSRF token.

- **Public catalog** checks the homepage, catalog search and price sorting, product details, and seller offers.
- **Buyer purchase smoke** creates a fresh demo account, places and pays for an order, retries payment, and reveals an assigned demo key. It also checks sign-out and sign-in. Use a fresh cookie jar or sign out before running. Each successful purchase consumes one seeded key.

Run either folder with Newman, for example:

```sh
newman run 'postman/Eneba API.postman_collection.json' --folder 'Public catalog'
newman run 'postman/Eneba API.postman_collection.json' --folder 'Buyer purchase smoke'
```
