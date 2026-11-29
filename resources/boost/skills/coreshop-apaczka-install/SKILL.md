---
name: coreshop-apaczka-install
description: Install and configure core45/coreshop-apaczka in a Coreshop shop. Covers the structured alternative address host change (Detect, then Convert, before any row is bound), the doctor loop, Composer and Boost, migrations, Apaczka credentials, the services and points syncs, binding rows with apaczka:install, markup, host adoption, the settings page, the webhook, the schedule and the privacy note.
license: BSD-2-Clause
metadata:
  author: core45
---

# Install core45/coreshop-apaczka

The full procedure is `vendor/core45/coreshop-apaczka/INSTALL.md` (`packages/coreshop-apaczka/INSTALL.md` in the monorepo). Read it once, then follow it. This file is the short loop.

This package needs the host change in INSTALL.md section **Structured alternative address**. Doctor id `apaczka.host.structured_address` fails until it is done.

## When to activate

- A task installs, repairs or configures Apaczka shipping, live prices, the Apaczka point picker, Apaczka shipments or the Apaczka webhook.
- `php artisan shipping:doctor` fails with an `apaczka.*` check id.

## Step 0: Detect the alternative address (before anything is bound)

Run these read-only commands in the host:

```bash
grep -rn "alternativeShippingAddress\|alternative_address\|alternativeAddress" app resources/views
grep -rn "shipping_address" app resources/views database/migrations
php artisan db:table orders | grep -E "shipping_(street|postal_code|city)"
```

- All three columns `shipping_street`, `shipping_postal_code`, `shipping_city` exist, and the checkout has three inputs (street, postcode, city): already structured. Go to the loop.
- Otherwise the host stores the alternative address as free text. **Stop. Do not bind any row.** Do the Convert steps of section **Structured alternative address** in INSTALL.md (it points to the same section of `vendor/core45/coreshop-shipping-core/INSTALL.md`), then come back here.
- Never parse an old free-text address into parts.

## Loop

1. `php artisan shipping:doctor --json | jq -e '.ok and ([.checks[].id | select(startswith("apaczka."))] | length > 0)'`. `true` means already installed: stop. Exit 0 with no `apaczka.*` id (another carrier passes) is **not** installed: run Step 0, then Composer.
2. Take the first failed check with severity `error`. Open the INSTALL.md section its `install_section` names (`core.*` and `host.*` ids: `vendor/core45/coreshop-shipping-core/INSTALL.md`). Do that section only.
3. Run doctor again. Same failed id twice: stop and ask the owner. One exception: `apaczka.host.structured_address` naming only orders placed before the conversion, while no row is bound yet: go on to Bind the row (`apaczka:install` records the conversion time).

Order of a fresh install: Structured alternative address Detect (Step 0), Composer (both packages required directly), Boost, Migrations (`migrate --pretend` first, stop on foreign drops), Structured alternative address Convert (when Detect said free text), Credentials, Services sync, Bind the row (`apaczka:install --dry-run`, then `--shipping-id=N --service=ID` or `--create --service=ID`), Markup, Points sync, Host adoption (shipping-core Pairs 14 to 17), Settings page, Webhook, Schedule, Privacy, Verify.

## Rules

- Never edit `vendor/`. Never run `php artisan migrate` on production without the owner.
- Never guess the shipping row id or the service id: read the tables `apaczka:install --dry-run` prints, and ask the owner which service goes on which row.
- `--force` only re-binds a row whose service is gone (`apaczka.bound_service_missing`) or when the owner asked.
- Never invent, print or log `APACZKA_APP_SECRET` or the webhook URL. Ask the owner; write the credentials to `.env` only.
- Markup, zone rates, COD limits and the sender address are the owner's business values: ask, never pick them.
- Done: `php artisan shipping:doctor` exits 0 with at least one `apaczka.*` check listed, and the package tests are green (`php artisan test --compact packages/coreshop-apaczka/tests` in the monorepo; in another shop they live in `vendor/` and `--filter=Apaczka` may find none, so doctor is the gate, see INSTALL.md Verify). Tell the owner the privacy policy must name Apaczka (Alsendo) as a processor.
