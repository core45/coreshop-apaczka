{{-- Guideline for core45/coreshop-apaczka. Short on purpose: the procedure lives in INSTALL.md. --}}

## Coreshop Apaczka

- `core45/coreshop-apaczka` adds Apaczka couriers and pickup points to a Coreshop shop: one `apaczka_{service_id}` shipping handler per account service for `core45/coreshop-shipping-core`, live prices with a per-row markup, the `apaczka-point-picker` map picker, shipments (labels, tracking, cancel, handover protocol), and the `apaczka:*` install and sync commands.
- To install or configure it, read `vendor/core45/coreshop-apaczka/INSTALL.md` first and follow it step by step. It sends you to `vendor/core45/coreshop-shipping-core/INSTALL.md` for host adoption.
- This package needs the host change in INSTALL.md section **Structured alternative address**. Doctor id `apaczka.host.structured_address` fails until it is done. Run that section's Detect step before binding any row; `apaczka:install` refuses to bind until the three `orders` columns exist.
- Never edit files under `vendor/`. Never guess the `shippings` row id or the service id for `apaczka:install`. Never invent, print or log `APACZKA_APP_SECRET` or the webhook URL: the owner supplies the credentials and they live in `.env` only.
- Both packages must be required directly in the root `composer.json`, or Boost ignores them.
- Done means `php artisan shipping:doctor` exits 0 with at least one `apaczka.*` check listed, and the package tests are green (`php artisan test --compact packages/coreshop-apaczka/tests` in the monorepo; in another shop they live in `vendor/` and `--filter=Apaczka` may find none, so doctor is the gate, see INSTALL.md Verify).
- Activate the `coreshop-apaczka-install` skill when installing, binding a shipping row, converting the alternative address, or setting up the Apaczka credentials, settings, webhook or schedule.
