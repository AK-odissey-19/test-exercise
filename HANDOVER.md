# Handover: Northbank ZA in Partners Summary

## Run it

Only Docker with Compose is needed. If a port is taken: `NB_WEB_PORT=9180 NB_APP_PORT=9181 docker compose up -d --build --wait`.

```sh
docker compose up -d --build --wait
```

- Operator screen: http://127.0.0.1:8180
- Dashboard JSON: http://127.0.0.1:8181/reports/partners-summary?partner=northbank_za&day=2026-06-02

```sh
# What would change? Writes nothing.
docker compose exec app php artisan partner-reports:import-northbank fixtures/initial.csv --dry-run
# Import, in delivery order.
docker compose exec app php artisan partner-reports:import-northbank fixtures/initial.csv
docker compose exec app php artisan partner-reports:import-northbank fixtures/replacement.csv
# Compare the dashboard with the portal: exit 0 match, 1 mismatch, 2 could not check.
docker compose run --rm reconcile python -m reconcile /data/portal.csv
```

`app/fixtures/` and `/data` hold the sample files. To import or check your own file, put it in `app/fixtures/`
(import) or `fixtures/` (portal file), or use the screen.

Import exit codes: `0` imported or nothing to change, `1` invalid file (nothing written, errors name the line),
`2` refused: the file would bring a day back to rows that were delivered before (even as part of another
file). `--force` applies it anyway.

### Without Docker

The task's own setup also works, on SQLite (PHP 8.2+, Composer). In `app/`:

```sh
composer install && cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate && php artisan test
```

Two PostgreSQL-only tests (locking, failure in the middle of a write) are skipped there. The command and the
summary endpoint work; the screen and the Python check need Docker.

## Final daily totals against the portal

After `initial.csv` then `replacement.csv`:

| Day | Dashboard: reg / FTD / ZAR | Portal | Result |
|---|---|---|---|
| 2026-06-02 | 18 / 3 / 169.70 | 18 / 3 / 169.70 | match |
| 2026-06-03 | 4 / 0 / 0.00 | 4 / 0 / 0.00 | match |

After `initial.csv` alone, 06-02 is 18 / 4 / 193.45 and the check fails, as it should. Registrations are 18
both times, so checking registrations only would miss the correction.

**What a match does not prove:** the portal file has daily totals only, so it cannot show that the split between
campaigns 101, 202 and unassigned is right. That mapping is covered by automated tests; spot-check a few
days per code in the portal.

## Before enabling the year backfill

1. Verify in a non-production copy first: imported rows are visible on the dashboard immediately.
2. Back up the database.
3. Confirm with Northbank that NB-A = 101 and NB-B = 202 for the whole year, and what NB-OLD was.
4. Get a portal export for the whole range, taken at about the same time as the CSVs.
5. `--dry-run` each file; review removed and unassigned codes (a truncated file looks like removed codes).
6. Import oldest first. All runs must exit 0.
7. Reconcile with `--from` and `--to` (up to 400 days per run), so days that exist only on our side are caught:
   `docker compose run --rm reconcile python -m reconcile /data/portal.csv --from 2025-06-01 --to 2026-05-31`
8. Every day must match exactly; explain calendar gaps. Check that another partner's numbers are unchanged.

A generated one-year file (36,500 rows) imports in under 2 seconds.

## Changes to existing behaviour

The response of `GET /reports/partners-summary` is unchanged. Keeping it unchanged on PostgreSQL needed two fixes,
covered by tests: sums are cast to integers (PostgreSQL returns them as strings, and the starter test fails there
without the cast) and unassigned (`null`) stays first in the order.

## Known limits

- An outdated file that was never imported, or that was edited, cannot be recognised: the CSV has no version or date.
- A voided day cannot be emptied: days absent from a file are left as they are.
- There is no authentication or CSRF protection. The upload screen and its endpoints are for local
  demonstration and must be protected before any shared deployment.
- The stack is a development setup (`artisan serve`, default passwords), not a production deployment.

## Unfinished, and how to verify it

- CI has not run on GitHub: push and check the workflow.
- Year backfill not tried on real partner data: follow the steps above on a copy first.
- Campaign split not checked against the portal: ask for a per-code export and compare.

## Verification

```sh
docker compose exec app php artisan test        # Laravel, on PostgreSQL
docker compose run --rm reconcile pytest -q     # reconciliation
docker compose build web                        # frontend tests, type check, build
bench/run.sh                                    # PostgreSQL vs ClickHouse, see bench/RESULTS.md
```

CI (`.github/workflows/ci.yml`) runs the same plus the delivery scenario. It has not yet run on GitHub.

## Scope

Required by the task: `SPEC.md`, the command, the preserved endpoint, feature tests, this handover. Beyond it, to
show the role's stack: HTTP preview and import with the React screen, the Python check, the ClickHouse
measurement, CI. These additions go well past the three-hour timebox the task sets.

Conclusion of the measurement: ClickHouse is not worth adopting for this dashboard (`bench/RESULTS.md`).

## How AI was used

Built with AI coding tools and Spec Kit: spec, clarification, plan and tasks before code (`specs/`). Separate agents,
each limited to one directory and working from the written contract, built the import, the Python check, the
screen and the measurement. A different agent answered the clarification questions in a domain role; its answers
are assumptions, not business confirmation. Output was checked by tests written first, an end-to-end run and an
independent review.

Found by that checking: PostgreSQL breaking the existing response, a lockfile that did not install on the stated
PHP version, tests failing without Docker, PHP's 2 MB upload limit, a large file exhausting memory, and an import that could overwrite numbers
changed after its preview. All are fixed.
