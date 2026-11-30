# Install and configure core45/coreshop-apaczka

Read this whole file once. Then do the steps in order. Do one step at a time.
Run each command exactly as written. After each command, compare the output with "Expect".

Words used here:
- **doctor** means `php artisan shipping:doctor`.
- **host** means this shop's own code under `app/`, `config/`, `resources/`, `database/`.
- **owner** means the person who runs the shop. Only the owner has the Apaczka credentials.
- **anchor** means an exact string. Find it with `grep -rn 'ANCHOR' app resources config database`. Never use line numbers.
- **shipping-core INSTALL** means `vendor/core45/coreshop-shipping-core/INSTALL.md` (`packages/coreshop-shipping-core/INSTALL.md` in the monorepo this package was built in).

Never print, log, echo or commit `APACZKA_APP_SECRET`, and never paste the webhook URL (it carries a token derived from the secret) into a shared log. Never invent a value for a credential. When a step needs a value only the owner has, ask the owner for it and wait.

**This package needs a host change first.** The checkout must store the alternative delivery address as three order columns (street, postcode, city), not one free-text line. `apaczka:install` refuses to bind a row until the columns exist, and doctor id `apaczka.host.structured_address` fails until the host writes them. See **Structured alternative address**. Run its Detect step before you bind any row.

## Stop conditions

Stop and ask the owner when any of these happens:
- Doctor prints the same failing check id twice after you tried a fix. One exception: see the note on `apaczka.host.structured_address` in Structured alternative address.
- A step needs a change inside `vendor/`. Never edit `vendor/`.
- A migration would drop or rename a column or table that is not from this package, shipping-core or the structured-address host change.
- A `shippings` row holds a `handler` key that no installed package registers (doctor id `core.handlers_registered`) and it is not an `apaczka_*` key.
- You are on production (`APP_ENV=production`) and a step runs `php artisan migrate`, or writes the `.env` file.
- `apaczka:install` needs a shipping id or a service id and you cannot tell from its tables which row or which service the owner wants. Never guess N or ID.
- The structured-address Detect step finds an alternative-address field you cannot map to the Convert steps.
- A command prints a PHP error that this file does not mention.

## Step 0: Read-only check

```bash
php artisan shipping:doctor --json
echo "exit=$?"
```

Expect: one JSON object `{"ok": ..., "checks": [...]}` and then `exit=0` or `exit=1`.
Exit 0 alone does **not** mean Apaczka is installed: a shop that already passes doctor with another carrier (InPost) exits 0 with no `apaczka.*` check at all. Check both:

```bash
php artisan shipping:doctor --json | jq -e '.ok and ([.checks[].id | select(startswith("apaczka."))] | length > 0)'
```

If it prints `true`: Apaczka is already installed. Stop. Report "already installed".
If it prints `false` because no `apaczka.*` id is listed: the package is not installed or not loaded. Go to Composer.
If the command is not found (`There are no commands defined in the "shipping" namespace`): go to Composer.

Each check in `checks` has: `id`, `passed`, `severity` (`error` or `warning`), `message`, `file`, `anchor`, `fix`, `install_section`.
Only a failed check with severity `error` makes the exit code 1. A warning never does.
`install_section` names the section of an INSTALL.md that explains the fix. For `core.*` and `host.*` ids it is a section of shipping-core INSTALL. For `apaczka.*` ids it is a section of this file.

Then run the Detect step of **Structured alternative address** (three read-only commands). If it says "free text", do that section's Convert steps before Bind the row.

Where each Apaczka check is explained:

| Check id | Severity | Section |
|---|---|---|
| `apaczka.doctor_failed` | error | Migrations |
| `apaczka.credentials`, `apaczka.api_reachable` | error | Credentials |
| `apaczka.services_synced`, `apaczka.handlers_registered` | error | Services sync |
| `apaczka.services_fresh` | warning | Services sync |
| `apaczka.bound_service_missing` | error | Bind the row |
| `apaczka.no_bound_row`, `apaczka.row_zone_rate` | warning | Bind the row |
| `apaczka.points_synced` | error | Points sync |
| `apaczka.points_shrunk` | warning | Points sync |
| `apaczka.host.structured_address` | error | Structured alternative address |
| `apaczka.sender_incomplete`, `apaczka.cod_bank_account` | error | Settings page |
| `apaczka.cod_limit_default` | warning | Settings page |
| `apaczka.webhook` | error | Webhook |
| `apaczka.schedule` | warning | Schedule |
| `apaczka.privacy` | warning | Privacy |

`apaczka.api_reachable` appears only while the credentials are set: it is the doctor's one network call (`me/`, 5 seconds). `apaczka.services_fresh` appears only once services are stored. While a package table is missing, the only Apaczka check is `apaczka.doctor_failed`.

## Composer

1. Check that BOTH packages are required directly in the root `composer.json` (not only in `require-dev`, not only as a dependency):

```bash
jq -e '.require["core45/coreshop-shipping-core"], .require["core45/coreshop-apaczka"]' composer.json
echo "exit=$?"
```

Expect when both are required: two version strings, then `exit=0`. When one is missing: `null` is printed for it and `exit=1`. Boost ignores packages that are only pulled in as dependencies.

Without `jq`: `php -r '$c = json_decode(file_get_contents("composer.json"), true); var_dump($c["require"]["core45/coreshop-shipping-core"] ?? null, $c["require"]["core45/coreshop-apaczka"] ?? null);'`. Expect two strings, not `NULL`.

2. If either is missing, run:

```bash
composer require core45/coreshop-shipping-core core45/coreshop-apaczka
```

Expect: `Package operations` and no error. This package needs shipping-core 1.2 or newer. On a resolution error, stop and report the full message.

3. Confirm Laravel found the service providers:

```bash
php artisan list | grep -E "apaczka|shipping:doctor"
```

Expect these commands (the description text may differ a little):

```
  apaczka:install            Bind a shipping method to an Apaczka service
  apaczka:refresh-shipments  Refresh the status of unfinished Apaczka shipments
  apaczka:resolve-send       Resolve an Apaczka shipment whose send ended without an answer
  apaczka:sync-points        Sync the Apaczka pickup points of the bound services
  apaczka:sync-services      Sync the account services from Apaczka
  apaczka:uninstall          Unbind Apaczka shipping rows (tables and shipments are kept)
  shipping:doctor            Check that shipping-core and the registered shipping handlers are installed correctly
```

If the `apaczka:*` commands are missing, run `php artisan package:discover` and check again.

Accept: the seven commands above are listed.

## Boost (only if boost.json exists)

1. Check:

```bash
ls boost.json
```

If the file does not exist, skip to Migrations.

2. Add both packages and both skills (idempotent; it creates a missing array):

```bash
jq '.packages = ((.packages // []) + ["core45/coreshop-shipping-core", "core45/coreshop-apaczka"] | unique) | .skills = ((.skills // []) + ["coreshop-shipping-development", "coreshop-apaczka-install"] | unique)' boost.json > boost.json.new && mv boost.json.new boost.json
```

`unique` sorts the arrays and `jq` rewrites the indentation to 2 spaces; accept both. Without `jq`, add the two package names to `"packages"` and the two skill names to `"skills"` by hand (create `"skills": []` if it is missing).

3. Check, then update:

```bash
jq -e '(.packages | index("core45/coreshop-apaczka")) != null and (.skills | index("coreshop-apaczka-install")) != null' boost.json
php artisan boost:update
```

Expect: `true`, then no error. The skill appears under `.claude/skills/coreshop-apaczka-install/` (Claude Code) and `.agents/skills/coreshop-apaczka-install/` (other agents), and the package guideline is added to `CLAUDE.md` / `AGENTS.md`.

Accept: `ls .claude/skills/coreshop-apaczka-install/SKILL.md` prints the path (or the `.agents/` one).

## Migrations

Both packages load their own migrations. You never publish them.

- shipping-core: `add_handler_to_shippings_table`, `create_shipments_table`, `create_shipment_events_table` and the newer ones listed in shipping-core INSTALL.
- This package: `create_apaczka_services_table`, `create_apaczka_points_table`, `create_apaczka_shipping_rows_table`. They only create tables.
- The orders columns `shipping_street`, `shipping_postal_code` and `shipping_city` are **not** in this package: they are a host migration (Structured alternative address).

1. Show what would run:

```bash
php artisan migrate --pretend | grep -iE '^\s+[0-9]{4}_[0-9]{2}_[0-9]{2}_|drop |rename '
```

Expect: the header lines of the pending migrations (file name followed by dots) and any destructive statement. A `drop` or `rename` under a header that is not one of the migrations above: stop and ask the owner, because `php artisan migrate` runs every pending migration.

2. If `APP_ENV=production`, stop and ask the owner before step 3.
3. Run:

```bash
php artisan migrate
```

Expect: a line ending in `DONE` for each pending migration.

4. Run doctor. Expect `[PASS] core.column`, `[PASS] core.shipments_tables`, and `apaczka.doctor_failed` gone. Other `apaczka.*` checks may now fail: the next sections fix them.

Accept: `php artisan shipping:doctor --json | jq -e '[.checks[] | select(.id == "apaczka.doctor_failed")] | length == 0'` prints `true`.

## Credentials

Prices, labels, tracking and the syncs need an Apaczka WebAPI application. Ask the owner for these values. They come from the Apaczka panel (Integracje > API). **Do not invent them, do not print them back, and never put them in `system_settings`, config files, tests or logs. They go in `.env` only.**

| `.env` key | What |
|---|---|
| `APACZKA_APP_ID` | The WebAPI app id |
| `APACZKA_APP_SECRET` | The WebAPI app secret. Never print it |
| `APACZKA_SANDBOX` | `true` (the default) uses `panel-sandbox.apaczka.pl`, `false` uses `www.apaczka.pl`. A sandbox app works only with `true`, a production app only with `false` |

1. Check what is set, without printing the values:

```bash
grep -cE '^APACZKA_APP_(ID|SECRET)=.+' .env
```

Expect: `2` when both are set. If `.env` does not exist (values come from the host's secret store), ask the owner to confirm instead.

2. If a value is missing, ask the owner. Add or replace the line in `.env` (on production only if the owner told you to touch the production `.env`), then `php artisan config:clear` if the shop caches config.

3. Run doctor. Expect `apaczka.credentials` passed. `apaczka.api_reachable` calls `me/`: "refused" means the app id, the secret or `APACZKA_SANDBOX` is wrong (ask the owner to re-check all three together); "did not answer" means a network problem. Do not retry in a loop.

Accept: doctor shows neither `apaczka.credentials` nor `apaczka.api_reachable` as failed.

## Services sync

`apaczka:sync-services` mirrors the account's `service_structure/` into `apaczka_services`. Allegro-only services are skipped. A stored service the account no longer lists is deactivated, never deleted. Each active service registers one handler `apaczka_{service_id}` on the next boot.

```bash
php artisan apaczka:sync-services
```

Expect: counts of created, updated and deactivated services, and no error. `apaczka:install` also runs it once when no service is stored.

Doctor ids: `apaczka.services_synced` (no active service stored: run the sync and read its output), `apaczka.services_fresh` (last sync older than 48 hours: run it, then check Schedule), `apaczka.handlers_registered` (services are stored but no `apaczka_*` handler is registered: run the sync again, which clears the cached service list, then run doctor in a new process; if it still fails, search the log for "Apaczka handler key is already taken").

Switching `APACZKA_SANDBOX` changes the service ids. After a switch, run the sync, then re-bind every row (Bind the row).

Accept: none of the three ids is failed.

Doctor id `apaczka.cod_capable` (warning): on-delivery payment is mapped for a bound service (Host adoption, Pair 17) whose synced service is not cash-on-delivery capable, so checkout never offers that payment for it. Run the sync again; if the service still shows no COD, ask the owner whether the Apaczka account offers it, or remove the service from `on_delivery_by_handler`.

## Bind the row

`apaczka:install` binds one `shippings` row to the handler `apaczka_{service_id}` (or creates one) and gives it a zero markup row. It never runs migrations, never guesses the row or the service, and is idempotent.

1. Look first. This writes nothing:

```bash
php artisan apaczka:install --dry-run
```

Expect: a table of the stored services (id, name, supplier, delivery `door`, `point` or both, COD, active) and a table of the shop's shipping rows (id, name, handler, zone rates, active). If it warns that the orders table lacks `shipping_street`, `shipping_postal_code` or `shipping_city`: do **Structured alternative address** first. Binding is refused until the columns exist.

2. Ask the owner which service goes on which row. Each Apaczka service is its own shipping method (for example a DHL courier row and an InPost point row). Then use exactly one of:

```bash
php artisan apaczka:install --shipping-id=N --service=ID
php artisan apaczka:install --create --service=ID
```

Use the real ids from the two tables. `--create` makes a new **inactive** row named after the service in every locale; tell the owner to add a zone rate and activate it.

Rules:
- `--shipping-id` and `--create` are exclusive. The service must be stored and active.
- A row bound to another carrier's handler is refused. Do not unbind it yourself: that is the other package's uninstall command and the owner's decision.
- `--force` moves a row that already holds another key. Use it only to re-bind a row whose service is gone (doctor id `apaczka.bound_service_missing`) or when the owner asked.
- Every bound row needs a **zone rate**: it gates the countries the row is offered in and is the fallback price when Apaczka does not answer. A row without one is hidden at checkout (doctor id `apaczka.row_zone_rate`, a warning). Zone rates are the owner's prices.

Expect: `[done] Bound shippings row N to the 'apaczka_ID' handler.` (or `[done] Created shippings row N ...`), then `Next: run php artisan shipping:doctor and fix what it reports.` The first successful bind also records when the structured columns were first seen (system setting `apaczka.structured_columns_seen_at`), which `apaczka.host.structured_address` reads.

`apaczka.bound_service_missing` (error) names a row whose service is not an active service of this account: removed from the account, Allegro-only, or the ids changed with a sandbox and production switch. The row has no handler and customers are not offered it. Run `php artisan apaczka:install --dry-run`, ask the owner which active service replaces it, then `php artisan apaczka:install --shipping-id=N --service=ID --force`.

Accept: doctor shows no failed `apaczka.bound_service_missing`, and `apaczka.no_bound_row` passed.

## Markup

Each bound row has a markup on top of the live Apaczka price: customer price = Apaczka gross price x (1 + percent / 100) + fixed, rounded up to a whole grosz. The fixed part is in the shop's main currency and is added once per Apaczka shipment. The default 0 and 0 keeps Apaczka's price unchanged.

The markup is edited on the admin page `admin/apaczka-shipping-rows` (user permission `Update:SystemSetting`), which lists the rows bound to Apaczka. The markup is the owner's business choice: ask, never pick a value yourself.

Live prices themselves are shipping-core's: a quote that fails, times out or has no exchange rate falls back to the row's zone rate. See `Live prices` in shipping-core INSTALL.

Accept: the page opens for an admin and lists every bound row.

## Points sync

A service that delivers to a point (`door_to_point` or `point_to_point`) needs its points in `apaczka_points`: checkout re-checks every chosen point against this table. `apaczka:sync-points` syncs only the points types of the services bound to rows.

```bash
php artisan apaczka:sync-points
```

Expect: one line per type, for example `Apaczka points INPOST: 23 456 listed.`, or `No bound Apaczka service needs pickup points.` A whole-country list can take a while (timeout 120 seconds per type).

A failed call changes nothing. A list that is empty, or under half the previous count of operating points, is stored but marks nothing stale; doctor id `apaczka.points_shrunk` warns about it. Run the sync again in a few minutes; if it shrinks again, tell the owner.

Doctor id `apaczka.points_synced` (error) names a bound point service with no operating point of its type stored, or one Apaczka gave no points type: run the sync; for a service without a points type, re-sync the services or bind another service.

Accept: `apaczka.points_synced` passed.

## Host adoption

shipping-core 1.2 asks the host for four changes this package relies on: live prices, the price lock, per-point cash on delivery and the wildcard on-delivery mapping. Open shipping-core INSTALL, section `Host adoption`, and do **Pair 14 to Pair 17** (and every earlier pair that doctor reports). It is a loop: fix only the first failed check, run doctor again, repeat.

For this package the wildcard mapping (Pair 17) is the one to set: in `config/coreshop-shipping.php`, `payment_rules.on_delivery_by_handler` gets one `'apaczka_*'` entry, either one payment id or `['door' => id, 'point' => id]`. Use the ids of the shop's own on-delivery payment methods; never copy ids from an example without checking the shop's payment methods table. Every id must also be in `on_delivery_payment_ids`.

Accept: no failed check with `install: Host adoption`, `core.payment_rules` is `[PASS]`, and the accept tests of Pairs 14 to 17 pass.

## Structured alternative address

This package needs the host change in INSTALL.md section **Structured alternative address**. Doctor id `apaczka.host.structured_address` fails until it is done.

Apaczka quotes and prints labels from a street, a postcode and a city. A customer who ships to an address other than their own must therefore enter it as three fields, and the order must store them as three columns. A free-text line is never parsed into parts: a guess sends parcels to the wrong place. The full procedure, with the reference implementation, is section `Structured alternative address` of shipping-core INSTALL (`vendor/core45/coreshop-shipping-core/INSTALL.md`; `packages/coreshop-shipping-core/INSTALL.md` in the monorepo). Do it there, step by step. This section says what has to be true at the end.

What the host change is:
- **Checkout fields.** The one free-text alternative-address input is replaced by three: street, postcode and city (Livewire `$alternativeShippingStreet`, `$alternativeShippingPostcode`, `$alternativeShippingCity`). The postcode and the city are part of the quote version, so changing either re-prices the shipping.
- **Session shape.** The destination entry holds `is_alternative`, `street`, `postcode`, `city` and `country_id`, written as a whole. An entry from the old free-text field has none of the three parts and reads as incomplete: the customer is asked again, with no 500 and no empty receiver.
- **Migration.** Three nullable order columns with these fixed names: `shipping_street` string(255), `shipping_postal_code` string(20), `shipping_city` string(255), added after `shipping_address`, and listed in the Order model's `$fillable`.
- **OrderCreator.** Order creation writes the three columns from the destination, and still writes `shipping_address` as the composed line of the trimmed parts, so readers of the old column keep working.
- **Existing orders** keep their free text and null columns. Nothing is backfilled. An old order delivered to a door with only free text is refused by this package as incomplete when a shipment is created: the owner enters the address on the order first.
- **Admin form.** The order form and infolist in Filament show and edit the three fields.

### Detect

Run these in the host before you bind any row. They are read-only.

```bash
grep -rn "alternativeShippingAddress\|alternative_address\|alternativeAddress" app resources/views
grep -rn "shipping_address" app resources/views database/migrations
php artisan db:table orders | grep -E "shipping_(street|postal_code|city)"
```

- **Already structured:** `db:table orders` lists all three columns, the checkout has three inputs (street, postcode, city) and no single alternative-address input, and the session store writes `street`, `postcode` and `city`. Skip Convert and go to Accept.
- **Free text:** one input or Livewire property holds the whole alternative address, or the orders table lacks a column, or the session or the order stores one string. Any one of these means Convert.
- A shop with no alternative delivery address at all: the columns are still required (doctor checks them). Add the migration of Convert step 1 only, and skip the rest.

### Convert

Follow the numbered steps of `### Convert` in shipping-core INSTALL, section `Structured alternative address`, in order: migration, destination object, session store, checkout component, OrderCreator, Filament form and infolist, lang keys for every active locale, and the acceptance test. Do not stop half way: a host with the columns but a checkout that still writes free text fails this check again.

Stop and ask the owner when the alternative-address field of this shop does not match those steps (another component, another session key, an API checkout).

After Convert, `apaczka.host.structured_address` also reads recent orders:
- With `apaczka.structured_columns_seen_at` recorded (the first successful `apaczka:install` bind writes it), it fails for any order created since then that has an alternative address but no `shipping_street`: the host still writes free text. The check names the order ids, the file `app/Services/Checkout/OrderCreator.php` and the anchor `alternative_address`.
- Without it, it reads the latest 50 orders with an alternative address. Orders placed before the conversion fail it too. If Convert is done and the order ids it names were placed before the conversion, this is not a second failure of the same fix: go on to **Bind the row**. `apaczka:install` records the time, and the check then reads only newer orders. The doctor never writes that setting itself.

Accept: doctor id `apaczka.host.structured_address` is `[PASS]`, and the host's structured-address test passes (`php artisan test --compact tests/Feature/Checkout/StructuredAlternativeAddressTest.php`, the test copied in Convert).

## Settings page

Filament page `admin/apaczka-settings`. The user needs `Update:SystemSetting`. It stores per-client values in `system_settings` (keys `apaczka.*`); only values that differ from the defaults are stored. The credentials are not editable there: the page only shows whether they are set.

Ask the owner for these values. They are business choices, not defaults to copy:
- **Sender**: name, contact person (optional), street, postcode, city, country code, phone, email. Doctor id `apaczka.sender_incomplete` (error) lists the missing fields. Shipments cannot be created without them.
- **Default pickup**: `SELF` (the shop drops parcels off) or `COURIER` (Apaczka sends a courier).
- **Default parcel**: length, width, height (mm) and weight (g), used when a product has no dimensions or weight.
- **Cash on delivery bank account**: the `bankaccount_id` registered in the Apaczka panel (preferred) or the account number, which must be a valid Polish NRB (26 digits) or IBAN (the page checks it with mod-97; a stored number that fails the check counts as none). Without an account checkout does not offer Apaczka cash on delivery, and a shipment with cash on delivery is refused. Doctor id `apaczka.cod_bank_account` (error) fails while a bound COD service is mapped to an on-delivery payment (Host adoption, Pair 17) and no account is set.
- **COD limit per service**: the highest cash on delivery total in PLN for each COD service, from the owner's Apaczka contract. Doctor id `apaczka.cod_limit_default` (warning) lists services that still use the default from `APACZKA_COD_MAX_AMOUNT` (5 000,00 PLN unless changed).
- **Label format**.

Accept: the page opens for an admin, and `apaczka.sender_incomplete` and `apaczka.cod_bank_account` are not failed.

## Webhook

Apaczka pushes every status change of a shipment to the shop. The package sends the push URL with every order (`push_tracking_url` in `order_send/`), so nothing has to be registered per order. The URL is `https://<shop>/webhooks/apaczka/<token>`. The token is 40 hex characters derived from `APACZKA_APP_SECRET`; there is no extra secret to set. Each push is also checked against Apaczka's HMAC signature. Without the push, `apaczka:refresh-shipments` still polls unfinished shipments (Schedule).

1. Check the route:

```bash
php artisan route:list --name=apaczka.webhook
```

Expect one `POST webhooks/apaczka/{secret}` line. The route is outside the `web` group (no session, no CSRF) and rate-limited to 120 requests a minute per IP. The shop must be reachable from the internet over HTTPS at `APP_URL`.

2. Doctor id `apaczka.webhook` (error) fails while the route is missing or `APACZKA_APP_SECRET` is unset. Doctor never prints the token or the URL.

3. Optional: the Apaczka panel can also hold an app-level default push URL (WebAPI settings; the per-order URL wins). Only if the owner wants it there, print the URL once for the owner, in a form that does not leave the conversation, and do not paste it into logs or reports:

```bash
php artisan tinker --execute 'echo route("apaczka.webhook", Core45\Apaczka\Support\WebhookSecret::path()), PHP_EOL;'
```

**Rotating `APACZKA_APP_SECRET` changes the webhook URL.** New orders carry the new URL. Orders sent before keep pushing to the old URL, which then answers 404, so their status arrives only by polling (`apaczka:refresh-shipments`, every 2 hours, for shipments with news in the last 45 days). If the owner stored the old URL as the default in the Apaczka panel, print the new one as in step 3 and ask the owner to replace it there.

Accept: `apaczka.webhook` passed.

## Schedule

The package schedules three commands, each only while the credentials are set, on one server, never twice at once:

| Command | Default (config `apaczka.schedule.*`) |
|---|---|
| `apaczka:sync-services` | `20 3 * * *` |
| `apaczka:sync-points` | `40 3 * * *` |
| `apaczka:refresh-shipments` | `25 */2 * * *` |

1. Check:

```bash
php artisan schedule:list | grep apaczka
```

Expect three lines, one per command above (the "Next Due" text follows your locale). An invalid expression in a published config falls back to the package default.

2. The schedule only runs if the server calls `php artisan schedule:run` every minute (cron or `php artisan schedule:work` under a process manager). You cannot see that from inside the shop: ask the owner or the host admin to confirm. `apaczka.services_fresh` warns when the services were not synced for 48 hours.

Accept: `apaczka.schedule` passed.

## Privacy

Tell the owner, and add to your report:
- The receiver's name, address, email and phone are sent to Apaczka (Alsendo) when a shipment is created. The privacy policy must name Apaczka (Alsendo) as a processor.
- The point picker loads the map script from `mapa.apaczka.pl` (map tiles from `osm.apaczka.pl`) only when an Apaczka point row is selected at checkout. Checkout cannot work without it, so it counts as strictly necessary for cookie consent: it is not gated behind a consent category.
- Nothing is logged: no request, header, body, credential or token.

Doctor id `apaczka.privacy` (warning) says "The privacy policy must name Apaczka (Alsendo) as a processor." until the owner confirms it. Once the owner confirms, set `APACZKA_PRIVACY_CONFIRMED=true` in `.env`. Do not edit the privacy policy text yourself unless the owner asks.

## Verify

```bash
php artisan shipping:doctor
echo "exit=$?"
```

Expect: doctor ends with `N checks: N passed, N warnings, 0 errors. OK` and `exit=0`. Warnings that may stay when the owner chose so: `apaczka.cod_limit_default`, `apaczka.privacy` (until the owner confirms), `apaczka.points_shrunk` (until the next sync).

The package tests: in the monorepo this package was built in, `php artisan test --compact packages/coreshop-apaczka/tests` (they run in the host suite on in-memory SQLite and never call Apaczka). In another shop the package tests live in `vendor/core45/coreshop-apaczka/tests` and are not part of the host suite, so `--filter=Apaczka` can match zero tests: "No tests found" is neither a pass nor a failure. There, doctor exit 0 is the gate, plus the host's own structured-address test (Structured alternative address, Accept). If a test fails, fix the host code, not the test. Do not run the full suite; ask the owner to run it.

Report to the owner: the rows you bound or created (id, name, service) and whether they are active and have a zone rate; whether the structured address was already there or converted; which of credentials, settings, webhook and schedule are done or waiting for the owner; the warnings that remain; the privacy note.

## Recovery

| Symptom | Cause | Fix |
|---|---|---|
| `apaczka:install` prints `The orders table lacks shipping_street ...` and refuses to bind | The host change is missing | Structured alternative address, Detect then Convert. |
| `apaczka:install` prints `Missing shippings.handler, apaczka_services.service_id ...` | Migrations did not run | Migrations. |
| `apaczka:install` prints `is bound to the 'x' handler` | The row belongs to another carrier package | Pick another row, or ask the owner. Never unbind it yourself. |
| `apaczka:install` prints `Apaczka service 'ID' is not stored` or `is inactive` | Wrong id, an Allegro-only service, or the account dropped it | Run `apaczka:sync-services` and pick an active id from the dry-run table. |
| Doctor `apaczka.bound_service_missing` | The bound service left the account, or the sandbox flag changed | Bind the row: re-bind with `--force` to an active service. |
| Doctor `apaczka.doctor_failed` | A package table or column is missing | Migrations. |
| A customer sees no Apaczka method | The row is inactive, has no zone rate for the country, or has no registered handler | `apaczka:install --dry-run` shows the row; zone rates and activation are the owner's. |
| A customer sees the zone price instead of the live price | Apaczka did not answer in time, refused the parcel, PLN has no exchange rate, the cart needs more than `apaczka.quote.max_parcels` (20) parcels, or the session asked for more than 20 fresh quotes in a minute | Expected fallback. See `Live prices` in shipping-core INSTALL. |
| A customer sees no points in the picker | No operating points of the service's type | Points sync. |
| A shipment says the receiver address is incomplete | An order placed with the old free-text field, or the host still writes free text | Enter the address on the order; check `apaczka.host.structured_address`. |
| A shipment shows "outcome unknown" | `order_send/` timed out or answered without a usable body (also a body status of 500 or more); Apaczka may or may not have created the order | Never resend blindly. The owner checks the Apaczka panel, then `php artisan apaczka:resolve-send` with `--order-id` (adopt the Apaczka order found there) or `--not-sent` (none exists; accepted only 10 minutes after the send started, since Apaczka may still be creating the order). |
| Status changes arrive late or never | Webhook URL changed (secret rotated), shop not reachable over HTTPS, or the schedule does not run | Webhook and Schedule. Polling still updates unfinished shipments every 2 hours. |
| The webhook answers 404 | The token in the URL does not match the current secret | Expected after a secret rotation for older orders; see Webhook. |
| Rolling back the install | | `php artisan apaczka:uninstall` clears the handler of the Apaczka rows and deletes their markup rows; tables, services, points and shipments stay. Then `composer remove core45/coreshop-apaczka` if the owner agrees. Never drop `apaczka_*`, `shipments` or `shipment_events` without a backup. Keep the structured address columns: they belong to the host. |
