# Feature Specification: Northbank ZA in Partners Summary

**Created**: 2026-12-13 | **Status**: Draft
**Input**: README.md (task), vacation.txt (role context)

Context: our company does not operate the advertised product. It analyses marketing campaigns that
acquire clients. Partners report registrations, first deposits and commission per tracking code; our
teams judge campaigns by these numbers. Operations will not enable Northbank until the dashboard is
shown to match the partner portal, and will then load one year of reports.

## Clarifications

### Session 2026-12-13 (answered by an independent domain-role agent; assumptions, not business confirmation)
- Q: How is an outdated file detected? → A: by content only (FR-006); no dates or mtime.
- Q: Repeated code on one day? → A: reject the file.
- Q: Header-only file? → A: reject.
- Q: Code matching? → A: trim, case-sensitive.
- Q: Amount formats? → A: two decimals only, no separators or plus sign.
- Q: Date limits? → A: reject future dates; no age limit.
- Q: Reconciliation coverage? → A: optional date range (FR-015), required before the year backfill.
- Q: Preview warnings? → A: facts only (before, after, removed, unassigned), no thresholds.

## User Scenarios & Testing

### User Story 1 - Operator imports a partner file safely (P1)
An operator imports one Northbank CSV from the command line.
1. Given an empty report, when initial.csv then replacement.csv are imported, then 02/06 is 18 / 3 / 16970 minor units and 03/06 is 4 / 0 / 0.
2. Given an imported file, when the same file is imported again, then nothing changes and the command succeeds.
3. Given an existing report, when a malformed file is imported, then the command fails and every stored row is unchanged.
4. Given a corrected file, when imported, then codes missing from it for its days are removed and days absent from it are untouched.

### User Story 2 - Existing dashboard shows the result (P1)
1. Campaign 101 is NB-A, 202 is NB-B, unknown codes are one unassigned group (campaign null).
2. The response for an existing partner is byte-for-byte compatible: same keys, integer values, same order.

### User Story 3 - Operator sees consequences before writing (P2)
1. A preview lists, per day, old and new totals, removed codes and unassigned codes, and writes nothing.
2. A file that would bring a day back to rows delivered before and since replaced is refused unless the operator forces it.

### User Story 4 - Independent reconciliation with the portal (P2)
1. Given a portal CSV, every day is compared with what the dashboard endpoint returns; any difference is listed and the check fails.

### User Story 5 - Operations works in a browser (P3)
1. Upload a file, read the preview, confirm the import, see the campaign table for a day, reconcile with a portal CSV.

### User Story 6 - Reporting performance is measured (P3)
1. A repeatable measurement on a large synthetic volume compares the primary database with an analytical store and states when the latter pays off.

### Edge Cases
Signed commission (-0.75); duplicate (day, code) in one file; header-only file; wrong or reordered header;
UTF-8 BOM and CRLF; impossible date (31/02); negative or non-integer counts; thousands separators or other
than two decimals; concurrent imports; a day in the portal with no data on the dashboard.

## Requirements

### Functional
- FR-001 A CSV is a complete snapshot of Northbank for each day present; applying it replaces those days only, for that partner only.
- FR-002 The whole file is validated before anything is written; writing is atomic.
- FR-003 Errors name the line and the reason; failure is a non-zero exit.
- FR-004 Repeating a delivery is safe.
- FR-005 Every applied import is recorded (file name, content hash, time, row count, forced). Every successful run, unchanged ones included, records the content hash of each day in the file. Previews and refused or failed runs record nothing.
- FR-006 If applying a file would change nothing (values and campaign), succeed without writing report data or an import record. A file is superseded, and refused unless forced, if any day it would change has rows that were delivered for that day before, in any file. Limit: a day's old rows that were never imported cannot be detected.
- FR-007 A preview mode writes nothing.
- FR-014 A header-only file, a repeated (day, code), and a date after today in Africa/Johannesburg are rejected. Codes are trimmed, then matched case-sensitively; an empty code is rejected, as is one with control or format characters or a space other than U+0020. Files over 5 MB are rejected. Amounts must match `-?digits.dd`; -0.00 is 0.
- FR-015 Reconciliation can check every calendar day of a given range; a day absent from the portal file must be empty on the dashboard.
- FR-008 Dates are DD/MM/YYYY partner calendar dates, stored as dates without timezone conversion.
- FR-009 Commission is signed, two decimals, stored as integer minor units with no floating point.
- FR-010 Unknown tracking codes are stored unassigned and listed to the operator.
- FR-011 The existing endpoint and its response are preserved.
- FR-012 Reconciliation is independent of the importer and reads only the portal file and the public endpoint.
- FR-013 The browser screen uses the same import rules as the command line.

### Key Entities
Report row (partner, day, code, campaign, registrations, first deposits, commission); Import (file, hash, time, outcome); Day history (partner, day, content hash).

## Success Criteria
- SC-001 After both deliveries, 100% of portal days match on all three measures.
- SC-002 No failed import changes any stored value.
- SC-003 A one-year file imports in under 30 seconds.
- SC-004 An operator can get from a clean clone to a reconciled dashboard using only the written handover.

## Assumptions
- Partner identifier is `northbank_za`.
- Portal totals are daily only, so reconciliation cannot prove the per-campaign split; tests cover the mapping.
- No authentication exists in the application; the browser screen is for local demonstration.

## Out of Scope
Queues, message brokers, Rust, authentication, a generic multi-partner framework, scheduled fetching.
