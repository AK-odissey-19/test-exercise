# SPEC: add Northbank ZA to Partners Summary

## Affected data flow
```
Northbank CSV -> Artisan command (or web upload) -> validate whole file -> one transaction:
replace the file's days in partner_reports -> GET /reports/partners-summary -> dashboard
Portal CSV -> independent Python check <- same GET endpoint
```
PostgreSQL is the only source of truth: the whole stack runs in Docker, and PostgreSQL is what the role
works with. The task only says SQLite is sufficient, so the change of database is our choice, not a request. ClickHouse holds generated data for a performance measurement only.

## Acceptance checks
1. initial.csv then replacement.csv: 2026-06-02 = 18 / 3 / 16970, 2026-06-03 = 4 / 0 / 0; NB-OLD gone.
2. After initial.csv alone 06-02 does not match the portal (4 deposits, 19345): the check must detect it.
3. NB-A -> 101, NB-B -> 202; other codes are unassigned, listed and included in totals.
4. Re-importing the latest file changes nothing. A file that would bring a day back to rows delivered before and
   since replaced is refused (exit 2) without --force, also when those rows came in a different file.
5. A malformed file (header, date, future date, amount, count, duplicate, no rows) exits 1 and changes nothing.
6. Existing partner response is unchanged in keys, integer types and order (on PostgreSQL this needs explicit work).
7. Another partner's rows and days absent from a file are untouched.

## Open business questions (provisional recommendation)
| Question | Recommendation |
|---|---|
| Can Northbank add an export timestamp? An old file never imported cannot be detected. | Ask for it; until then block known content only. |
| What does "enable" mean? Imported rows are visible at once. | Verify in a non-production copy before importing into production. |
| How is a voided day reported? A snapshot of present days cannot empty a day. | Ask partner; no silent deletes. |
| A file truncated at a line end passes validation and removes codes. | Preview every correction; ask for a control total. |
| Were NB-A=101 and NB-B=202 all year? What was NB-OLD? | Confirm before the backfill. |
| Partner reporting timezone; can the current day appear? | Assume Africa/Johannesburg; today accepted. |
| Accept other number formats, or repeated codes per day? | Reject until confirmed. |
| Who signs off, and can the portal export per code? | Portal totals are daily only, so the split is not provable by reconciliation. |
| Partner identifier | `northbank_za` |

## Scope
Required: import command, endpoint preserved, feature tests, handover. Additions beyond the README (the vacancy
stack, built and committed after the core): Python reconciliation, React screen, ClickHouse measurement.
