# Partners Summary Constitution

## Core Principles

### I. Numbers must be trustworthy
Reports drive money and campaign decisions. A report is either fully applied or not applied at all.
Money is integer minor units; floats are forbidden. Partner calendar dates are never timezone-converted.
Unknown data stays visible; it is never silently dropped or guessed.

### II. Tests first for every data rule (NON-NEGOTIABLE)
Each import, validation and reconciliation rule has a failing test before its implementation.
Tests run on the same database engine as the application (PostgreSQL).

### III. Existing consumers are not broken
The response of GET /reports/partners-summary keeps its shape, types and ordering.

### IV. Docker only
Every service and every command runs in containers. Nothing depends on the host toolchain.

### V. Simple inside
Each component does one job with the least code that does it. PostgreSQL is the only source of truth.
No abstraction for a partner that does not exist yet.

## Workflow

Spec, clarify, plan, tasks, implement. Implementation output is checked against the specification and tests
by someone other than its author. Every technology has a written reason and a written failure mode.

**Version**: 1.0.0 | **Ratified**: 2026-12-13 | **Last Amended**: 2026-12-13
