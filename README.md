# Partners Summary: Northbank ZA

Imports the Northbank ZA Affiliate Report into the Partners Summary and checks it against the partner portal.
The original task is in [TASK.md](TASK.md).

## Run it

Requirement: Docker with Compose.

```sh
git clone git@github.com:AK-odissey-19/test-exercise.git
cd test-exercise
docker compose up -d --build --wait
```

Dependencies, `.env`, application key and database migrations are set up automatically.

| What | Where |
|---|---|
| Operator screen | http://127.0.0.1:8180 |
| Dashboard JSON | http://127.0.0.1:8181/reports/partners-summary?partner=northbank_za&day=2026-06-02 |

Port already taken: `NB_WEB_PORT=9180 NB_APP_PORT=9181 docker compose up -d --build --wait`.

## Try it

```sh
docker compose exec app php artisan partner-reports:import-northbank fixtures/initial.csv
docker compose exec app php artisan partner-reports:import-northbank fixtures/replacement.csv
docker compose run --rm reconcile python -m reconcile /data/portal.csv
```

The last command prints `MATCH: 2 days checked`.

## Tests

```sh
docker compose exec app php artisan test
docker compose run --rm reconcile pytest -q
```

## Stop

```sh
docker compose down       # keep the data
docker compose down -v    # delete the data
```

## Documents

- [HANDOVER.md](HANDOVER.md): for Operations; command options, results against the portal, checks before the
  year backfill, known limits, running without Docker.
- [SPEC.md](SPEC.md): data flow, acceptance checks, open business questions.
- [bench/RESULTS.md](bench/RESULTS.md): PostgreSQL against ClickHouse.

## Layout

`app/` Laravel, `reconcile/` Python check, `web/` React screen, `bench/` measurement, `specs/` Spec Kit
artifacts, `starter/` and `fixtures/` as received.
