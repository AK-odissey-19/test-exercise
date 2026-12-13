# Tasks: Northbank ZA

Owners work in separate directories and follow plan.md, data-model.md and contracts/api.md.

## Phase 1: Setup (blocks core)
- [x] T001 Docker Compose, Laravel 12, PostgreSQL, starter tests baseline (docker-compose.yml, app/, docker/)

## Phase 2: Core - US1, US2, US3 [owner: core agent, directory app/]
- [x] T002 [US2] Test then fix integer types and NULLS FIRST order in app/routes/web.php
- [x] T003 [US1] Migration for imports and day ownership in app/database/migrations/
- [x] T004 [US1] Parser and validation, tests first, app/app/PartnerReports/ and app/tests/
- [x] T005 [US1] Atomic replace with advisory lock, no-op and superseded-file rules, tests first, app/app/PartnerReports/
- [x] T006 [US1] Command with --dry-run and --force, feature tests for correction, replay, failure, app/app/Console/Commands/
- [x] T007 [US3] Preview and import HTTP endpoints with tests, app/routes/api.php

## Phase 3: US4 [P] [owner: reconcile agent, directory reconcile/]
- [x] T008 [P] [US4] Tests then FastAPI service, CLI and Dockerfile, reconcile/

## Phase 4: US5 [P] [owner: web agent, directory web/]
- [x] T009 [P] [US5] React + TypeScript screen, Dockerfile, nginx.conf, web/

## Phase 5: US6 [P] [owner: bench agent, directory bench/]
- [x] T010 [P] [US6] Generated-data measurement PostgreSQL vs ClickHouse, bench/

## Phase 6: Integration and polish
- [x] T011 Add reconcile and web services to docker-compose.yml (ClickHouse stays in bench/compose.yml); run the end-to-end scenario
- [x] T012 [P] CI workflow .github/workflows/ci.yml
- [x] T013 Independent review against spec.md; fix findings
- [x] T014 HANDOVER.md with real output; verify from a clean clone

Dependencies: T001 -> Phase 2. Phases 3-4 need only the contracts. Phase 2-5 -> Phase 6.
MVP: T001-T006 plus a minimal HANDOVER.md.
