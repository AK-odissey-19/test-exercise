# Implementation Plan: Northbank ZA

**Spec**: spec.md | **Contracts**: contracts/api.md | **Data model**: data-model.md

## Technical context
| Component | Choice | Why | If it fails |
|---|---|---|---|
| app | PHP 8.4, Laravel 12 | required | nothing is written |
| db | PostgreSQL 17 | only source of truth, in the vacancy stack | dashboard and import unavailable |
| reconcile | Python 3, FastAPI, pytest | independent second implementation of the comparison | import and dashboard keep working |
| web | React + TypeScript (Vite), served by nginx which proxies to app and reconcile | operator screen | CLI keeps working |
| clickhouse | ClickHouse | copy for measurement only | nothing user-facing is affected |

## Constitution check
I pass (validate all, one transaction, integer money). II pass (tests first). III pass (explicit integer casts and
NULLS FIRST). IV pass (compose only). V pass (no queue, no generic partner framework).

## Structure
```
app/        Laravel; domain code in app/app/PartnerReports/
reconcile/  FastAPI service and CLI, tests
web/        React screen, Dockerfile, nginx.conf
bench/      ClickHouse vs PostgreSQL measurement
fixtures/   partner files
docker-compose.yml, .github/workflows/ci.yml, SPEC.md, HANDOVER.md
```

## Design decisions (research)
- Parsing: PHP stream CSV reader, exact header, strict per-field regex; money parsed as string to minor units.
- Concurrency: `pg_advisory_xact_lock` per partner inside the write transaction; works for CLI and HTTP alike, no cache needed. Rejected: Isolatable (CLI only).
- Replace strategy: delete the file's days, insert the file's rows. Rejected: upsert (keeps removed codes).
- Preview and apply share one service so the screen cannot disagree with the command.
- Endpoint: cast sums to bigint (PostgreSQL returns numeric as a string) and order campaign NULLS FIRST (SQLite behaviour consumers saw).
- ClickHouse: measured with generated data by a script; no application dependency.
