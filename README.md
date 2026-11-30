# core45/coreshop-apaczka

To install, run `composer require core45/coreshop-shipping-core core45/coreshop-apaczka`, then tell your AI agent:

> Install and configure core45/coreshop-apaczka by following vendor/core45/coreshop-apaczka/INSTALL.md.

**Read this first: the package needs a host change.** The checkout must store the alternative delivery
address as three order columns (`shipping_street`, `shipping_postal_code`, `shipping_city`), not one
free-text line. `apaczka:install` refuses to bind a row until the columns exist, and doctor id
`apaczka.host.structured_address` fails until the host writes them. INSTALL.md, section
"Structured alternative address", says how to detect the old field and convert it.

Apaczka (apaczka.pl, Alsendo) is a Polish multi-carrier broker: one account gives DPD, DHL, UPS,
Pocztex, Orlen Paczka, GLS, InPost and more. This package lets customers pick any service the
account offers, including pickup points on the official Apaczka map, at a live price, and lets the
owner book shipments, print labels and follow tracking in the panel. It builds on
`core45/coreshop-shipping-core` ^1.2. Like the other shipping packages it is **not** a generic
Laravel package: it assumes the Coreshop kernel (`App\Models\Shipping`, `App\Models\Currency`,
the `shippings` and `orders` tables). No shop name, price or carrier is hardcoded.

## What it does

- **Checkout.** Every Apaczka service bound to a shipping row is a shipping method. A service that
  delivers to a point shows the Apaczka map filtered to that carrier (and to cash-on-delivery points
  when on-delivery payment is chosen). The price is Apaczka's live price plus the row's markup; if
  Apaczka does not answer, the row's zone rate is used.
- **Markup per row.** Panel page `admin/apaczka-shipping-rows`: a fixed sum (main currency, added once
  per Apaczka shipment, not per parcel) and a percent. Both 0 keeps Apaczka's price. The result is
  rounded up to a whole grosz.
- **Price lock.** The customer pays the price they saw while its quote is younger than 10 minutes.
  If the carrier price moved after that, checkout stops once, shows both amounts, and the customer
  confirms again.
- **Cash on delivery** is refused at a pickup point that does not accept it (checkout says why), and is
  not offered at all until a valid COD bank account is set.
- **On an order.** Create shipment (parcels, courier date and window, COD amount, insurance), print
  the label, cancel before handover, tracking by Apaczka's push and a polling fallback, and a bulk
  handover protocol action (`turn_in`).
- **Never booked twice.** `order_send/` is not idempotent. A send with an unknown outcome keeps the
  shipment open until the owner adopts the Apaczka order or confirms none was created
  (`apaczka:resolve-send` or the panel buttons).

## Owner checklist

The steps the shop owner does by hand, in order. The agent steps are in `INSTALL.md`.

1. **Migrate.** Run `php artisan migrate --pretend` first and read it: `migrate` runs every pending
   migration of the shop, not only these. Then `php artisan migrate`.
2. **Credentials.** In the Apaczka panel (Integracje > API) create a WebAPI application. Put
   `APACZKA_APP_ID`, `APACZKA_APP_SECRET` and `APACZKA_SANDBOX` (`true` for a sandbox app, `false`
   for production) in `.env` only. Never commit them. `php artisan config:clear` after every `.env`
   change if config is cached.
3. **Pick the services.** `php artisan apaczka:install --dry-run` lists the account's services and the
   shop's shipping rows. Decide which service goes on which row (each service is its own method).
   Give each Apaczka row a zone rate: it gates the countries and is the fallback price. If customers
   may pay on delivery, tell the agent which of your payment methods are the on-delivery ones (for
   door delivery and for pickup points).
4. **Settings page** `admin/apaczka-settings`: sender address and contact, default pickup (drop-off or
   courier), default parcel size and weight, label format, the COD limit per service from your
   Apaczka contract, and the COD bank account registered in the Apaczka panel (Polish NRB or IBAN).
5. **Markup** on `admin/apaczka-shipping-rows` (default 0 and 0).
6. **Privacy policy.** Name Apaczka (Alsendo) as a recipient of the receiver's name, address, email and
   phone. Then set `APACZKA_PRIVACY_CONFIRMED=true`.
7. **Production server.** `php artisan schedule:run` every minute; the shop reachable over HTTPS at
   `APP_URL` (the push webhook).
8. **Check.** `php artisan shipping:doctor` must end with `0 errors` and exit 0.

## Installation (manual)

```bash
composer require core45/coreshop-shipping-core core45/coreshop-apaczka
php artisan migrate --pretend      # read it first; on production ask the owner
php artisan migrate
php artisan apaczka:sync-services
php artisan apaczka:install --dry-run                    # lists services and shipping rows
php artisan apaczka:install --shipping-id=N --service=ID  # or --create --service=ID for a new, inactive row
php artisan apaczka:sync-points
php artisan shipping:doctor
```

`apaczka:install` never guesses the row or the service, never runs migrations and is idempotent.
`apaczka:uninstall [--dry-run]` clears the handler of the Apaczka rows and deletes their markup rows;
tables, services, points and shipments stay. The host adoption steps (live prices, price lock,
per-point COD, wildcard on-delivery mapping, structured address) are in shipping-core's INSTALL.md,
Pairs 14 to 17 and "Structured alternative address".

## Configuration

Package config `apaczka` (`config/apaczka.php`). Per-client business values (sender, parcel defaults,
COD account and limits, label format, markups) live in `system_settings` through the panel pages,
not in config.

| Key | Env | Default | Purpose |
|---|---|---|---|
| `app_id`, `app_secret` | `APACZKA_APP_ID`, `APACZKA_APP_SECRET` | - | WebAPI credentials. `.env` only; never logged or shown. |
| `sandbox` | `APACZKA_SANDBOX` | `true` | `panel-sandbox.apaczka.pl` or `www.apaczka.pl`. Switching changes the service ids: re-sync and re-bind. |
| `timeouts.quote`, `.default`, `.points` | - | `3`, `15`, `120` | Seconds per call. |
| `cod.max_amount` | `APACZKA_COD_MAX_AMOUNT` | `500000` | Default COD ceiling in grosze for services without their own limit. |
| `quote.breaker_seconds` | - | `120` | Live quotes stop for this long after a timeout. |
| `quote.request_budget_ms` | - | `4000` | Total quote time per page request. |
| `quote.max_parcels` | - | `20` | Above this the zone rate is used, with no Apaczka call. |
| `schedule.services`, `.points`, `.refresh` | - | `20 3 * * *`, `40 3 * * *`, `25 */2 * * *` | Cron for the syncs and the tracking poll. |
| `map.script_url` | - | `https://mapa.apaczka.pl/client/apaczka.map.js` | Official map widget (https only). |
| `map.supplier_aliases` | - | `[]` | API supplier name to widget supplier code, when they differ. |
| `tracking_url` | - | `null` | Public tracking page pattern, when known. |
| `refresh.max_age_days` | - | `45` | Stop polling unfinished shipments with no news for this long. |
| `privacy_confirmed` | `APACZKA_PRIVACY_CONFIRMED` | `false` | Owner confirms the privacy policy names Apaczka. |
| `filament.panel_id`, `.navigation_group` | - | `admin`, `null` | Where the panel pages appear. |

## How it works

- **API client** (`Api/ApaczkaClient`, `ApaczkaSigner`): every call is a form POST with `app_id`,
  `request` (JSON string), `expires` and `signature` (lowercase hex HMAC-SHA256 of
  `app_id:route:request:expires`, key `app_secret`). A body `status` other than 200 is an
  `ApaczkaException` with the message, never the secret. A timeout, a 5xx, a non-JSON body or a body
  status of 500 or more is an *unknown outcome*, never a definite refusal.
- **Services**: `apaczka_services`, filled by `apaczka:sync-services`. Allegro-only services are
  skipped. An empty or malformed answer deactivates nothing.
- **Handlers**: one `ApaczkaServiceHandler` per active service, key `apaczka_{service_id}`, registered
  in `boot()` from a cached copy of the table. Any failure registers nothing and the doctor reports
  it, so a shop never fails to boot.
- **Points**: `apaczka_points`, synced nightly only for the point types of bound services.
  `resolvePoint()` always re-reads this table, so a point sent by the browser is re-checked.
- **Picker**: Livewire `apaczka-point-picker`, loading the map script only while an Apaczka point row is
  selected. It dispatches `DELIVERY_POINT_SELECTED_EVENT` with `{handler, code}`.
- **Quotes**: `ApaczkaPriceQuoter` calls `order_valuation/`, converts PLN to the main currency and
  applies the markup. A circuit breaker and a per-request budget keep a cold checkout fast. Any failure
  returns null and the host uses the zone rate.
- **Shipments**: `order_send/` once per shipping-core shipment line. Each attempt holds a random
  token checked under the row lock; the Apaczka order id is saved right after the send and replayed on
  retry. "Confirm not sent" opens only 10 minutes after the attempt started.
- **Tracking**: `POST /webhooks/apaczka/{token}`. The token is derived from `APACZKA_APP_SECRET`
  (rotating the secret changes the URL; older orders then update by polling). The push signature is
  checked (HMAC-SHA256 of `{app_id}::{json}:`), the body is size-bounded, a bad signature answers
  400, and Europe/Warsaw times are read correctly across DST. `apaczka:refresh-shipments` polls
  unfinished shipments every two hours.
- **Doctor**: registered with shipping-core's `DoctorCheckProviders`, so its `apaczka.*` checks run
  even when no handler is registered. INSTALL.md says what each failing id means.

## Commands

| Command | What |
|---|---|
| `apaczka:sync-services` | Mirror the account's services. Daily. |
| `apaczka:sync-points` | Sync pickup points of bound point services. Daily. |
| `apaczka:refresh-shipments` | Poll unfinished shipments. Every two hours. |
| `apaczka:install` | Bind a row (`--dry-run`, `--shipping-id=N --service=ID`, `--create`, `--force`). |
| `apaczka:uninstall` | Unbind the Apaczka rows. |
| `apaczka:resolve-send` | Resolve an unknown send: `--order-id` adopts the Apaczka order, `--not-sent` confirms none exists. |

## Not yet verified against a live account

The Apaczka API facts the package was built from (endpoints, signing, field names, sources) are in
`API-FACTS.md`.


Every HTTP call in the tests is faked. Until these are checked with sandbox credentials, treat them
as assumptions. Do this before the first real shipment:

- [ ] Unit of `cod.amount` and `shipment_value` (assumed grosze): send one sandbox COD order and confirm
      `order/{id}/` echoes the same number. **A wrong guess is 100x. Never ship real COD before this.**
- [ ] `service_structure` item shape and the COD option keys (`cod` / `cash_on_delivery` assumed). If
      wrong, COD is never offered (doctor `apaczka.cod_capable` warns).
- [ ] `order_valuation` with a receiver that has only country, postcode and city.
- [ ] Push signature form: raw text vs the SDK's re-encoded `response` (both accepted; check `{}` vs
      `[]` for empty objects). Save one real push, secrets removed, as `tests/Fixtures/push.json`.
- [ ] `order/{id}/` returns `comment` (adoption by reference in `apaczka:resolve-send --order-id`).
- [ ] `pickup_hours/` response shape (courier windows).
- [ ] `turn_in/` accepts one protocol mixing carriers; ids sent as integers.
- [ ] Map widget supplier codes vs API supplier names (fill `map.supplier_aliases`), and the widget's
      `foreign_access_point_id` equals the `code` from `points/{type}/`.
- [ ] Status list, tracking page URL (`tracking_url`), label formats.
- [ ] Browser check: switching to cash on delivery re-filters the map to COD points.

## Known limitations

- A late push stamped earlier can move a non-final local fallback status back (sandbox, no waybill).
- A worker frozen over 10 minutes before its HTTP call could still send after "confirm not sent" and a
  retry. The extra Apaczka order is logged with its id for the owner to cancel.
- The live-quote throttle (20 fresh quotes a minute per session) may show zone rates after many address
  edits.

## Tests

In the monorepo: `php artisan test --compact packages/coreshop-apaczka/tests`. Standalone: copy the
package, point the shipping-core repository at a local path, then
`composer install && vendor/bin/pest && vendor/bin/phpstan analyse`.
