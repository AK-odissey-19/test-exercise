#!/usr/bin/env bash
# PostgreSQL vs ClickHouse on generated partner_reports data. Writes bench/RESULTS.md.
# Needs only Docker (plus the shell's usual awk/sort/diff). Works with bash 3.2.
#   VOLUMES="partners:days:codes_per_day ..."  RUNS=15  bench/run.sh
set -euo pipefail

cd "$(dirname "$0")"
VOLUMES=${VOLUMES:-"1:365:10 20:1095:46 50:1095:183"}
RUNS=${RUNS:-15}
LAST_DAY=2026-12-12       # fixed, so every run generates the same data
DASHBOARD_DAY=2026-06-02
YEAR_FROM=2025-12-13      # the 365 days ending on LAST_DAY

TMP=$(mktemp -d)
compose() { docker compose -f compose.yml "$@"; }
cleanup() { compose down -v --remove-orphans >/dev/null 2>&1 || true; rm -rf "$TMP"; }
trap cleanup EXIT
trap 'exit 130' INT TERM

pg() { compose exec -T postgres psql -U bench -d bench -X -q -At -v ON_ERROR_STOP=1 -F "$(printf '\t')" -P 'null=\N' "$@"; }
ch() { compose exec -T clickhouse clickhouse-client --user bench --password bench --database bench "$@"; }
die() { echo "FAIL: $*" >&2; exit 1; }

SECONDS=0
compose down -v --remove-orphans >/dev/null 2>&1 || true
compose up -d --wait

SUMS_PG='SUM(registrations)::bigint, SUM(first_deposits)::bigint, SUM(commission_minor)::bigint'
SUMS_CH='SUM(registrations), SUM(first_deposits), SUM(commission_minor)'

# $1 = query id, $2 = engine (pg | ch | rollup)
query() {
  local sums=$SUMS_PG table=partner_reports month="date_trunc('month', day)::date" one="partner = 'northbank_za' AND"
  [ "$2" = ch ] && { sums=$SUMS_CH; month='toStartOfMonth(day)'; }
  [ "$2" = rollup ] && table=daily_rollup
  case $1 in
    dashboard)
      echo "SELECT campaign, $sums FROM $table WHERE partner = 'northbank_za' AND day = '$DASHBOARD_DAY' GROUP BY campaign ORDER BY campaign ASC NULLS FIRST" ;;
    year_one|year_all)
      [ "$1" = year_all ] && one=''
      echo "SELECT campaign, $month AS month, $sums FROM $table WHERE $one day BETWEEN '$YEAR_FROM' AND '$LAST_DAY' GROUP BY campaign, month ORDER BY campaign ASC NULLS FIRST, month" ;;
  esac
}

median() { sort -n | awk '{a[NR]=$1} END {if (!NR) exit 1; m=(NR%2) ? a[(NR+1)/2] : (a[NR/2]+a[NR/2+1])/2; printf "%.3f", m}'; }

# Server-side time in ms, median of $RUNS; one extra first run is discarded as warm-up.
time_pg() {
  local i q; q=$(query "$1" "$2")
  for i in $(seq 0 "$RUNS"); do echo "EXPLAIN (ANALYZE, TIMING OFF, SUMMARY ON) $q;"; done | pg >"$TMP/explain"
  awk '/^Planning Time:/ {p=$3} /^Execution Time:/ {if (n++) print p+$3}' "$TMP/explain" >"$TMP/times"
  [ "$(wc -l <"$TMP/times")" -eq "$RUNS" ] || die "expected $RUNS PostgreSQL timings"
  median <"$TMP/times"
}
time_ch() {
  local i q; q=$(query "$1" ch)
  for i in $(seq 0 "$RUNS"); do echo "$q FORMAT JSON;"; done | ch --multiquery >"$TMP/json"
  awk -F'[:,]' '/"elapsed"/ {if (n++) print $2*1000}' "$TMP/json" >"$TMP/times"
  [ "$(wc -l <"$TMP/times")" -eq "$RUNS" ] || die "expected $RUNS ClickHouse timings"
  median <"$TMP/times"
}

# Both engines (and the rollup, for the yearly queries) must return identical, non-empty results.
verify() {
  pg -c "$(query "$1" pg)" >"$TMP/pg.tsv"
  ch -q "$(query "$1" ch)" >"$TMP/ch.tsv"
  [ -s "$TMP/pg.tsv" ] || die "$1 returned no rows"
  diff "$TMP/pg.tsv" "$TMP/ch.tsv" >&2 || die "$1: PostgreSQL and ClickHouse disagree"
  if [ "$1" != dashboard ]; then
    pg -c "$(query "$1" rollup)" >"$TMP/rollup.tsv"
    diff "$TMP/pg.tsv" "$TMP/rollup.tsv" >&2 || die "$1: rollup disagrees"
  fi
}

ratio() { awk -v a="$1" -v b="$2" 'BEGIN {printf (b > 0 && a/b >= 1) ? "ClickHouse %.1fx faster" : "PostgreSQL %.1fx faster", (a/b >= 1) ? a/b : b/a}'; }

: >"$TMP/timings"; : >"$TMP/storage"; : >"$TMP/plans"

for volume in $VOLUMES; do
  IFS=: read -r partners days codes <<<"$volume"
  rows=$((partners * days * codes))
  echo "== $rows rows ($partners partners, $days days, $codes codes per day)"

  # Row n maps to (day, partner, code): rows arrive day by day, as daily imports would append them.
  # The same integer formulas run in both engines.
  day_no="(n / ($partners * $codes))"
  partner_no="((n / $codes) % $partners)"
  code_no="(n % $codes)"
  # Scrambled so the columns do not compress unrealistically well; no overflow below ~2.8e9 rows.
  regs="((n * 2654435761) % 4294967291) % 50"
  deps="((n * 2246822519) % 4294967291) % 11"
  comm="((n * 3266489917) % 4294967291) % 200001"

  # Table and unique constraint as in app/database/migrations/2026_01_01_000000_create_partner_reports.php
  pg >"$TMP/load_pg" <<SQL
SET client_min_messages = warning;
DROP TABLE IF EXISTS partner_reports, daily_rollup;
CREATE TABLE partner_reports (
  id bigserial PRIMARY KEY,
  partner varchar(255) NOT NULL,
  day date NOT NULL,
  code varchar(255) NOT NULL,
  campaign integer,
  registrations integer NOT NULL,
  first_deposits integer NOT NULL,
  commission_minor bigint NOT NULL,
  CONSTRAINT partner_reports_partner_day_code_unique UNIQUE (partner, day, code)
);
\timing on
INSERT INTO partner_reports (partner, day, code, campaign, registrations, first_deposits, commission_minor)
SELECT CASE WHEN $partner_no = 0 THEN 'northbank_za' ELSE 'partner_' || $partner_no END,
       DATE '$LAST_DAY' - ($days - 1) + $day_no::int,
       'NB-' || $code_no,
       CASE $code_no % 3 WHEN 0 THEN 101 WHEN 1 THEN 202 END,
       $regs, $deps, $comm - 100000
FROM generate_series(0::bigint, $rows - 1) AS g(n);
\timing off
VACUUM ANALYZE partner_reports;
\timing on
CREATE TABLE daily_rollup AS
  SELECT partner, day, campaign, SUM(registrations)::bigint AS registrations,
         SUM(first_deposits)::bigint AS first_deposits, SUM(commission_minor)::bigint AS commission_minor
  FROM partner_reports GROUP BY partner, day, campaign;
CREATE INDEX ON daily_rollup (partner, day);
\timing off
VACUUM ANALYZE daily_rollup;
CHECKPOINT;
SQL

  ch --multiquery >/dev/null <<SQL
DROP TABLE IF EXISTS partner_reports SYNC;
CREATE TABLE partner_reports (
  partner LowCardinality(String),
  day Date,
  code String,
  campaign Nullable(UInt32),
  registrations Int32,
  first_deposits Int32,
  commission_minor Int64
) ENGINE = MergeTree ORDER BY (partner, day, code);
SQL
  # toInt64 keeps the arithmetic signed: numbers() yields UInt64.
  ch --time -q "INSERT INTO partner_reports
    SELECT if(intDiv(n, $codes) % $partners = 0, 'northbank_za', concat('partner_', toString(intDiv(n, $codes) % $partners))),
           toDate('$LAST_DAY') - ($days - 1) + intDiv(n, $partners * $codes),
           concat('NB-', toString($code_no)),
           multiIf($code_no % 3 = 0, 101, $code_no % 3 = 1, 202, NULL),
           $regs, $deps, toInt64($comm) - 100000
    FROM (SELECT toInt64(number) AS n FROM numbers($rows))
    SETTINGS max_partitions_per_insert_block = 0" 2>"$TMP/load_ch.tmp" >/dev/null \
    || { sed 's/^/  /' "$TMP/load_ch.tmp" >&2; die "ClickHouse load"; }
  ch -q "OPTIMIZE TABLE partner_reports FINAL"

  # "/" truncates integers in PostgreSQL but yields a float in ClickHouse, hence intDiv above; this check catches such slips.
  totals="SELECT count(*), SUM(registrations), SUM(first_deposits), SUM(commission_minor), count(DISTINCT partner), count(DISTINCT day), count(DISTINCT code), count(campaign) FROM partner_reports"
  per_key="SELECT partner, count(*), SUM(commission_minor) FROM partner_reports GROUP BY partner ORDER BY partner"
  for check in "$totals" "$per_key"; do
    pg -c "$check" >"$TMP/pg.tsv"
    ch -q "$check SETTINGS count_distinct_implementation = 'uniqExact'" >"$TMP/ch.tsv"
    diff "$TMP/pg.tsv" "$TMP/ch.tsv" >&2 || die "generated data differs"
  done
  [ "$(pg -c 'SELECT count(*) FROM partner_reports')" -eq "$rows" ] || die "row count"

  for q in dashboard year_one year_all; do
    verify "$q"
    p=$(time_pg "$q" pg); c=$(time_ch "$q"); r=-
    [ "$q" != dashboard ] && r=$(time_pg "$q" rollup)
    echo "$q	$rows	$p	$c	$r	$(ratio "$p" "$c")	$(wc -l <"$TMP/pg.tsv" | tr -d ' ')" >>"$TMP/timings"
    echo "   $q: postgres ${p} ms, clickhouse ${c} ms, rollup ${r} ms"
    plan=$(pg -c "EXPLAIN (COSTS OFF) $(query "$q" pg)" | grep -oE '(Parallel )?(Index Only Scan|Index Scan|Bitmap Heap Scan|Seq Scan)[^(]*|Workers Planned: [0-9]+' | tr '\n' ';' | sed 's/ *;$//; s/ *;/; /g')
    echo "| $rows | $q | $plan |" >>"$TMP/plans"
  done

  pg_size=$(pg -c "SELECT pg_size_pretty(pg_total_relation_size('partner_reports'))")
  rollup_size=$(pg -c "SELECT pg_size_pretty(pg_total_relation_size('daily_rollup'))")
  rollup_rows=$(pg -c "SELECT count(*) FROM daily_rollup")
  ch_size=$(ch -q "SELECT formatReadableSize(sum(bytes_on_disk)) FROM system.parts WHERE database = 'bench' AND table = 'partner_reports' AND active")
  pg_load=$(awk '/^Time:/ {printf "%.1f", $2/1000; exit}' "$TMP/load_pg")
  rollup_build=$(awk '/^Time:/ {if (++n > 1) s+=$2} END {printf "%.1f", s/1000}' "$TMP/load_pg")
  ch_load=$(tail -n 1 "$TMP/load_ch.tmp")
  echo "| $rows | $partners / $days / $codes | $pg_size, ${pg_load} s | $ch_size, ${ch_load} s | $rollup_rows rows, $rollup_size, ${rollup_build} s |" >>"$TMP/storage"
done

table() { # $1 = query id
  echo '| Rows in table | Result rows | PostgreSQL, ms | ClickHouse, ms | PostgreSQL daily rollup, ms | Raw PostgreSQL vs ClickHouse |'
  echo '|---:|---:|---:|---:|---:|---|'
  awk -F'\t' -v q="$1" '$1 == q {printf "| %s | %s | %s | %s | %s | %s |\n", $2, $7, $3, $4, $5, $6}' "$TMP/timings"
}

{
  cat <<MD
# PostgreSQL vs ClickHouse: measured results

Generated by \`bench/run.sh\` on $(date -u '+%Y-%m-%d %H:%M UTC') (total ${SECONDS} s). All data is synthetic.
Every query returned identical results on both engines (and on the rollup) before it was timed.

## Environment

- Host: $(uname -sm), $(sysctl -n machdep.cpu.brand_string 2>/dev/null || echo 'CPU n/a')
- Docker $(docker version --format '{{.Server.Version}}') on $(docker info --format '{{.OperatingSystem}}, {{.NCPU}} CPUs, {{.MemTotal}} bytes of memory')
- $(pg -c 'SELECT version()')
- ClickHouse $(ch -q 'SELECT version()')
- PostgreSQL defaults: shared_buffers $(pg -c 'SHOW shared_buffers'), work_mem $(pg -c 'SHOW work_mem'), max_parallel_workers_per_gather $(pg -c 'SHOW max_parallel_workers_per_gather'), jit $(pg -c 'SHOW jit')
- ClickHouse defaults: max_threads $(ch -q "SELECT value FROM system.settings WHERE name = 'max_threads'" | tr -d "\\\\'")
- Time: server-side, median of $RUNS runs after one discarded warm-up run. PostgreSQL = planning + execution from
  \`EXPLAIN (ANALYZE, TIMING OFF)\`; ClickHouse = \`statistics.elapsed\` of \`FORMAT JSON\`.

## (a) Dashboard query: one partner, one day, grouped by campaign

$(table dashboard)

## (b1) One partner, one year, by campaign and month

$(table year_one)

## (b2) All partners, one year, by campaign and month

$(table year_all)

## Size on disk and load time

| Rows | Partners / days / codes per day | PostgreSQL (table + indexes), load | ClickHouse, load | Daily rollup in PostgreSQL, build |
|---:|---|---|---|---|
$(cat "$TMP/storage")

## PostgreSQL plans used

| Rows | Query | Scan |
|---:|---|---|
$(cat "$TMP/plans")

MD
  cat conclusion.md
} >"$TMP/RESULTS.md"
cp "$TMP/RESULTS.md" RESULTS.md
echo "Wrote $(pwd)/RESULTS.md in ${SECONDS} s"
