## Conclusion

This text is written by hand (`bench/conclusion.md`) from the run of 2026-12-13; the tables above are regenerated,
this text is not.

**Do not adopt ClickHouse for this dashboard.**

- The dashboard reads one partner and one day. PostgreSQL answers it from the existing unique index
  `(partner, day, code)` in well under 1 ms at every volume tested, including 10 million rows. ClickHouse takes a
  few milliseconds: its sparse index reads whole granules (8192 rows by default) and each query has a fixed
  overhead. Users would not notice either, but ClickHouse is not an improvement.
- One year of Northbank is a few thousand rows. At that size PostgreSQL is also faster for the yearly reports.
- ClickHouse does pay off for wide scans. At about 1 million rows it is ahead on yearly aggregations, but by
  milliseconds. At 10 million rows the all-partner year takes roughly 0.6 s in PostgreSQL and a few tens of
  milliseconds in ClickHouse, and it stores the data in far less space.
- A daily rollup in PostgreSQL (`partner, day, campaign`) gives the same yearly results, and on 10 million rows was
  faster than ClickHouse on the raw rows (at 1 million the two were about equal). Try it first. It can be updated
  inside the import transaction, so it cannot lag or disagree. Its limit: it only answers the groupings it was built
  for (here, nothing by tracking code).

Reconsider ClickHouse when all of these hold: tens of millions of rows or more, people exploring arbitrary
groupings and filters that no rollup covers, and PostgreSQL (tuned, with rollups) measurably too slow for them.

## If it were adopted: feeding it from PostgreSQL

Not built or measured here. PostgreSQL stays the only source of truth; the dashboard's correctness must not depend
on the copy.

- A correction **deletes** rows (a code can disappear from a day). Append-only copying by id would keep the removed
  rows and overstate the totals.
- Simplest option: partition the ClickHouse table by month (or partner and month while partners are few). A scheduled
  job uses `partner_report_days.import_id` to find months changed since it last loaded them, reads each whole month
  with the `postgresql()` table function into a staging table, then runs `ALTER TABLE ... REPLACE PARTITION`.
  Readers see the old month or the new one. Re-running the job is harmless.
- Alternative for near-real-time: change data capture from the write-ahead log (for example PeerDB / ClickPipes)
  into `ReplacingMergeTree` with a delete flag. Queries then need `FINAL` or equivalent, and there is a replication
  slot to monitor: a stopped consumer makes PostgreSQL keep WAL until the disk fills.
- Either way, compare daily totals between the two databases on a schedule and alert on any difference. Failure
  mode: ClickHouse is stale or down; imports and the dashboard keep working.

## Caveats

- Synthetic data: uniform, the same number of codes every day, pseudo-random values. Real partners are skewed, and
  ClickHouse compression on real data may differ considerably.
- Volumes above a few thousand rows are hypothetical: more partners, three years and more codes per day. The rows per
  partner and day grow too (10, 46, 183).
- Default settings on both sides, apart from container shared memory. PostgreSQL uses at most 2 parallel workers per
  query and a 128 MB buffer cache; ClickHouse uses all CPUs. Tuning PostgreSQL would likely narrow the wide-scan gap.
- Warm cache only (one run discarded). Cold-cache behaviour was not measured.
- Best case for both: freshly loaded, PostgreSQL vacuumed, ClickHouse merged with `OPTIMIZE ... FINAL`, no
  concurrent queries or writes. Load times are one bulk insert each, not the application's import.
- Single node in a virtual machine on a laptop. No replication, network, PHP or HTTP time; for the dashboard those
  would likely dominate the database time.
- The two timers are not identical: PostgreSQL's excludes sending the result, ClickHouse's includes formatting it.
  This matters for sub-millisecond queries, not for the conclusion.
- The PostgreSQL table DDL is copied into `run.sh` from the migration. If the migration changes, change both.
