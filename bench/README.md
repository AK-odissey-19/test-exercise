# PostgreSQL vs ClickHouse measurement

```sh
bench/run.sh
```

Needs only Docker. Takes about two to three minutes (longer the first time, while images download) and writes
[RESULTS.md](RESULTS.md).

It starts its own Compose project `northbank-bench` (`compose.yml`: PostgreSQL 17 and a pinned ClickHouse, no
published ports, no connection to the application), generates the same synthetic rows in both, stops with an error
unless every query returns identical results, times each query, and removes the containers and volumes on exit.
The largest volume needs a few GB of free disk in Docker.

Queries: the dashboard's partner + day, and one year by campaign and month (one partner, and all partners). The
dashboard query is written with the integer casts and `NULLS FIRST` order from `specs/001-northbank-import/plan.md`.

Smaller or larger runs: `VOLUMES="partners:days:codes_per_day ..." RUNS=15 bench/run.sh`
(default `"1:365:10 20:1095:46 50:1095:183"`).
