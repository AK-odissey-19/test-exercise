# Contracts

## Command
`php artisan partner-reports:import-northbank {file} {--dry-run} {--force}`
Exit 0 applied or previewed; 1 invalid file, over 5 MB or unreadable; 2 stale without --force.
Stale (superseded): a day the file would change has rows that were delivered for that day before.
Prints per day: old totals -> new totals, removed codes, unassigned codes. Errors: `line N: reason`.

## HTTP (Laravel, routes/api.php, no auth - local demonstration)
`POST /api/partners/northbank/preview` multipart `file` (max 5 MB)
`POST /api/partners/northbank/imports` multipart `file`, optional `force` (`0`, `1`, `true`, `false`),
optional `expected_state` (the `state_token` of a preview)

200 (preview) / 201 (import):
```json
{"data":{"file_sha256":"…","state_token":"…","stale":false,"unchanged":false,"import_id":null,
 "days":[{"day":"2026-06-02",
   "before":{"registrations":18,"first_deposits":4,"commission_minor":19345},
   "after":{"registrations":18,"first_deposits":3,"commission_minor":16970},
   "removed_codes":["NB-OLD"],"unassigned_codes":["NB-X"]}]}}
```
`state_token` is returned by preview only: a SHA-256 of the stored rows (partner, day, code, campaign,
registrations, first_deposits, commission_minor) of the days in the file.
`before` is null for a new day. `import_id` is an integer after an import that wrote; when `unchanged` is true no report data or import record is written (an import only records the day contents
it saw, used to detect superseded files), `import_id` is null and the status is 200 for both endpoints.
`stale` is true when a day the file would change has rows that were delivered for that day before.
Errors:
- 422: `{"message":"…","errors":[{"line":3,"message":"…"}]}`. Every 422 of these two endpoints has this shape.
  Invalid file contents are listed in `errors` (`line` is null when the error is not about one line, such as no
  data rows; at most 100 errors). Request problems (missing file, over 5 MB, upload failure, invalid field) are
  described in `message` only, with `errors: []`.
- 409 (import only), nothing written:
  - `{"message":"The report changed since the preview. Preview again.","code":"state_changed"}` when
    `expected_state` is given and differs from the current state. Checked inside the locked transaction,
    before anything else, also with `force`.
  - `{"message":"…","code":"superseded"}` for a superseded file without `force` (preview returns 200 with stale=true).
- 413 `{"message":"…"}` when the request body exceeds PHP `post_max_size`.

## Existing (unchanged)
Filters that can match nothing (year 0000, a partner that is not UTF-8 text) return 200 `{"data":[]}`.
`GET /reports/partners-summary?partner=northbank_za&day=2026-06-02` ->
`{"data":[{"campaign":null,"registrations":2,"first_deposits":0,"commission_minor":-75}, …]}` integers; null campaign first.

## Reconciliation (Python)
`POST /reconcile` multipart `file` (portal CSV `day,registrations,first_deposits,commission_zar`, day YYYY-MM-DD), form `partner` default `northbank_za`, optional `from`, `to` (YYYY-MM-DD, both or neither, max 400 days)
200: `{"match":false,"days":[{"day":"2026-06-02","portal":{"registrations":18,"first_deposits":3,"commission_minor":16970},"dashboard":{…same keys},"differences":["first_deposits","commission_minor"]}]}`
A day with no dashboard rows has dashboard totals of zero and `"missing":true`.
422 bad portal file `{"message":"…"}`; 502 dashboard unreachable or unexpected response `{"message":"…"}`.
`GET /health` -> 200.
With a range, every calendar day in it is checked; a day absent from the portal file has `"portal":null` and differs (`"unexpected_data"`) if the dashboard returns rows. A day in the portal file always appears, inside the range or not.
CLI: `python -m reconcile <portal.csv> [--url URL] [--partner P] [--from D --to D]`; exit 0 match, 1 mismatch, 2 could not check.
Env `DASHBOARD_URL` (compose: the app service).

## Web routing (nginx in `web`, host 127.0.0.1:8180)
`/api/*` and `/reports/*` -> app; `/reconcile` -> reconcile; everything else static.

### Reconciliation response details
- `missing: true` sits on the day object; the key is absent otherwise. Success is decided by `match` and `differences`, not by `missing`.
- A portal day with no dashboard rows is a mismatch even if the portal shows zeros.
- A range day absent from both sides has `portal: null`, `missing: true`, `differences: []`.
- All errors are `{"message": "…"}`.
- nginx must set `client_max_body_size 6m` and `proxy_read_timeout 300s` for `/reconcile`.
