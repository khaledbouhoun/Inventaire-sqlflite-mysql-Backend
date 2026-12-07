# Release notes — Zakawatt Inventaire, December 2026

Branch: `claude/zealous-mendel-y1wava` in the three repositories
(backend, Android employee app 1.1.0+2, Windows back-office 1.0.0+1).
Status: **verified in test environments, not deployed.**

## What changes

**Security and accounts**
- Personal Sanctum tokens per employee and device (the shared `X-API-KEY`
  only filters traffic). Roles `employee` / `admin`; administrative routes
  require `admin`. An employee only reads and writes their own lines and QR
  records.
- Transition switch `ALLOW_LEGACY_CLIENTS=true` lets 1.0.0 phones keep
  sending during the upgrade; set it to `false` once no phone runs 1.0.0.

**Offline synchronization**
- Phone SQLite schema v5: pending queue with retry, revision checks
  (`inv_rev`), idempotent uploads (`inv_uuid` + `inv_client_rev`), explicit
  conflicts instead of silent overwrites, history of discarded values.
- Remote deletion: deleted lines become tombstones; phones receive
  deletions, corrections and restores through `GET /api/invontaies/changes`
  (shared change counter, per-phone cursor). A pending local edit of a
  deleted line becomes a "deleted on the server" conflict (keep my value /
  accept the deletion).
- Administrator restore: `POST /api/invontaies/{id}/restore`.
- Deleting a product, emplacement or round that is still used answers
  `409 in_use`; the Windows app explains why in French.

**Fixed**
- Home refresh no longer deletes QR records that are not uploaded yet.
- An APK built without `API_KEY` shows "not configured" instead of failing
  silently, and release builds refuse to compile without it.
- `products.prd_qr` widened to `TEXT utf8mb4` ("Data too long" on long QR).
- QR generation is one request: `POST /api/gestqr/generate` stores the
  product's QR value and the QR record in one transaction (no half-sent
  generation). The two former endpoints still work for older phones.

## Database

Eight additive migrations, the last being `2026_12_09_000001` (tombstones and
change counter). See `docs/DATABASE_MIGRATION_GUIDE.md`.

## Verification summary (2026-12-07)

| Check | Result |
|---|---|
| Backend tests, SQLite | 104 passed |
| Backend tests, MySQL 8.0 | 106 passed |
| Migration rehearsal on production-like data (MySQL 8.0) | existing data identical, change numbers unique, idempotent |
| Migration on the **real** production backup | **not done yet** (backup not provided to the test environment) |
| Concurrency (480 uploads, 120 edits, 30 deletions in parallel) | change numbers unique, no duplicates, 1 × 503 retried by design |
| Android `flutter analyze` / `flutter test` | 0 errors / 93 passed |
| Windows `flutter analyze` / `flutter test` | 0 errors / 12 passed |
| Live integration (real API + MySQL + phone sync engine, 2 employees + admin) | 2/2 scenarios passed |
| Android debug APK / Windows Release build | see `docs/RELEASE_CHECKLIST.md` (built on the Windows PC) |

## Known limits

- Phones still on 1.0.0 do not receive deletions; they must be upgraded.
- QR records (`gestqr`) have no tombstones; deleting one is not propagated.
- Lines deleted with SQL are invisible to phones; use the API/back-office.
- Tombstones are kept forever (needed by long-offline phones).
- Android is distributed as a **debug** APK for now (decision of
  2026-12-07): no release key is used. See the app repository's
  `docs/EMPLOYEE_APP_UPGRADE_GUIDE.md` before installing it over 1.0.0.
