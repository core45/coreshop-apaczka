# core45/coreshop-apaczka

Apaczka couriers and pickup points for Coreshop, built on `core45/coreshop-shipping-core`.
Like the other shipping packages this is **not** a generic Laravel package: it assumes the
Coreshop kernel.

## Credentials

Create an API application in the Apaczka panel (Integracje > API) and set, in `.env` only:

- `APACZKA_APP_ID`
- `APACZKA_APP_SECRET`
- `APACZKA_SANDBOX=true` for the sandbox panel, `false` for production.

Never commit these values. Run `php artisan config:clear` after every `.env` change if config is cached.

Further sections (installation, handlers, shipments, webhook) are added by the following tasks.
