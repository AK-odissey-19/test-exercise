# Add a partner to Partners Summary

> **Solution:** start with [HANDOVER.md](HANDOVER.md) (run commands, results, limits) and [SPEC.md](SPEC.md).
> It runs in Docker on PostgreSQL; the setup steps below are the original task text.

Operations asks: “Please add Northbank ZA’s Affiliate Report to Partners Summary. Before we enable it, show me that the dashboard matches the partner portal. We’ll need the last year of reports.”

You own this change in an existing Laravel reporting flow. The starter provides the reporting table, a JSON summary route used by the dashboard, and a feature test for an existing partner. All partner data is synthetic.

## Start here

Use PHP 8.2+ with Laravel 12’s required extensions, PDO SQLite and Composer 2. Composer needs either the PHP `zip` extension or the `unzip` command to unpack packages. Work in a fresh directory, starting from the directory where you extracted this ZIP:

```sh
composer create-project --prefer-dist laravel/laravel app '^12.0'
cp -R starter/. app/
cp -R fixtures app/fixtures
cd app
touch database/database.sqlite
php artisan migrate
php artisan test
```

The first command creates a standard Laravel 12 project in `app/`. The copy commands add the starter files and fixtures. Migrate and test should pass before you change anything. The default Laravel SQLite configuration is sufficient. If setup blocks you, tell us the exact command and output where it stopped.

Timebox the required work to three hours after setup. Record unfinished work and how you would verify it. Use your usual tools, including AI. Be ready to demonstrate your changes and explain your decisions.

## Partner contract

- Each CSV is a complete snapshot for Northbank for every reporting day present in that file. A later file replaces those days for that partner. Input dates are DD/MM/YYYY in the partner’s local reporting calendar.
- NB-A maps to campaign 101 and NB-B to 202. Keep unknown tracking codes visible as unassigned. The portal includes them.
- Registrations and first deposits are counts. Commission is signed ZAR with two decimal places. The dashboard contract expresses it as integer minor units.
- fixtures/initial.csv and fixtures/replacement.csv are delivered in that order. fixtures/portal.csv is the independent daily total after both deliveries.

## Required delivery

1. Before coding, write a short SPEC.md with the affected data flow, your acceptance checks and any open business question. Give a provisional recommendation where needed.
2. Implement a Laravel Artisan command to import one Northbank file. An operator must be able to repeat a delivery safely. A malformed file must return a failure and leave the previous report intact. Choose the command signature and document it.
3. Demonstrate the result through the existing GET /reports/partners-summary endpoint. Preserve its response for existing consumers. Add Laravel feature tests covering the import and what the dashboard sees after a correction, replay and failed import.
4. Give Operations a short handover with runnable commands, a comparison of the final daily totals against the portal and your proposed checks before enabling a year-long backfill. Submit the app source and Composer lockfile, excluding vendor/, .env and local database files.

## Optional extension

If time remains, pick one small addition. For example, write an independent Python reconciliation check that compares Laravel’s JSON with the portal CSV and exits unsuccessfully on a mismatch. Or sketch how you would measure a reporting bottleneck and decide whether ClickHouse or a Rust worker would help. The full core score is available with Laravel alone. Stop at three hours even if you skip the extension.
