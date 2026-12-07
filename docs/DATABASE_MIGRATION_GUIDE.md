# Database migration guide (release 2026-12)

Applies to branch `claude/zealous-mendel-y1wava`. The step-by-step server
procedure is in `docs/DEPLOYMENT_RUNBOOK.md`; this guide explains what the
migrations do, how they were tested, and how to rehearse them on a copy of
the production backup **before** touching production.

Never run `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`, or
restore a dump over the live database.

## 1. Migrations added by this release

All are additive and idempotent (each checks the table/column/index before
creating it). Order is by file name:

| File | Change | Existing rows |
|---|---|---|
| `2026_12_06_000001_create_pointage_and_invontaie_if_missing` | creates `pointage` / `invontaie` only on an empty database | untouched |
| `2026_12_06_000002_add_sync_revision_to_invontaie` | `inv_qte` (if missing, NULL), `inv_rev` (default 1), `inv_uuid`, `inv_client_rev`, `inv_updated_at`, index `invontaie_inv_uuid_index` | new columns get defaults/NULL |
| `2026_12_07_000001_create_personal_access_tokens_if_missing` | Sanctum tokens table | — |
| `2026_12_07_000002_add_role_to_users` | `users.usr_role` default `employee` | everyone becomes `employee`; promote admins with `php artisan inventory:set-role <name> admin` |
| `2026_12_07_000003_add_correction_marker_to_invontaie` | `inv_corrected_at`, `inv_corrected_by` | NULL |
| `2026_12_07_000004_add_invontaie_identity_unique_index` | unique (usr, lemp, pntg, prd) index | **skipped with a warning when duplicates exist**; no row deleted or merged (see `docs/AUTH.md`, duplicates) |
| `2026_12_08_000001_widen_products_prd_qr_to_text` | `products.prd_qr` → `TEXT utf8mb4` when shorter | values unchanged |
| `2026_12_09_000001_add_inventory_tombstones_and_change_sequence` | `inv_deleted_at`, `inv_deleted_by`, `inv_seq` + table `sync_sequences` + indexes `invontaie_usr_seq_index`, `invontaie_seq_index` | `inv_seq` set once to `inv_no`; counter set to `MAX(inv_seq)` |

### `2026_12_09_000001` in detail

* **Timestamp/order:** `2026_12_09_000001` sorts after every other migration
  (latest previous one: `2026_12_08_000001`). It depends on `invontaie`
  existing and on `App\Support\SchemaInspector`; it returns early (no change)
  if `invontaie` does not exist. The date is in the future relative to the
  release; that is harmless, Laravel only uses the name for ordering.
* **Change numbers:** after the backfill every line has `inv_seq = inv_no`
  (unique because `inv_no` is the primary key). Every later write, deletion
  or restore takes the next value from `sync_sequences` inside the same
  transaction (`App\Services\SyncSequence`), so numbers stay unique and
  increasing. There is no UNIQUE constraint on `inv_seq`; uniqueness is
  checked by the queries below and by the tests.
* **Tombstones:** a deletion through the API/back-office sets
  `inv_deleted_at`/`inv_deleted_by` and a new `inv_seq`; the row stays. A row
  removed with SQL leaves no tombstone and phones never learn about it, so
  **delete only through the API or the back-office** from now on.
* **down()** is intentionally empty: removing tombstones would let deleted
  lines come back.

## 2. What was tested (2026-12-07)

Environment: MySQL 8.0.46 (production reports 8.0.41), PHP 8.3, isolated
databases in a disposable container. **The real production backup was not
available there, so it has NOT been restored or tested yet** (section 3).

1. **Production-like rehearsal**, twice (with and without a pre-existing
   `invontaie.inv_qte`): migrations of `origin/main` on an empty database,
   then the hand-made `pointage`/`invontaie` tables exactly as in
   `invontaie.sql`, then fake but realistic data
   (`tools/migration-rehearsal/simulate_production.py`): 4 users, 4
   emplacements, 2 rounds, 400 products (French text, long QR values), 247 QR
   records, 5,939 inventory lines with gaps in `inv_no`, 1,054 duplicate
   identity groups, NULL quantities. Then `php artisan migrate`.
   * Row counts and CRC32 checksums of every original column of `users`,
     `lemplacement`, `pointage`, `products`, `gestqr`, `invontaie`:
     **identical before/after**.
   * Indexes/foreign keys: all existing ones unchanged (including the three
     `gestqr` foreign keys); only `invontaie_inv_uuid_index`,
     `invontaie_seq_index`, `invontaie_usr_seq_index` and the
     `sync_sequences` primary key were added. The unique identity index was
     skipped because of the duplicates (as designed).
   * 5,939 lines, 5,939 distinct `inv_seq`, 0 NULL, `inv_seq = inv_no` for
     all, counter = 6000 = `MAX(inv_seq)`, no tombstone, `inv_rev` = 1.
   * Second `php artisan migrate`: "Nothing to migrate".
2. **Full backend test suite on MySQL** (`DB_CONNECTION=mysql`): 106 tests
   pass (after making the two test classes that commit reset the schema on a
   real server; production code unchanged). On SQLite: 104 pass.
3. **Concurrency on MySQL** through the HTTP API: 480 uploads (240 new
   lines, each sent twice, 16 in parallel), 120 concurrent edits and 30
   administrator deletions at the same time: all change numbers distinct,
   counter = max, 0 duplicate identities, every second edit applied once,
   30 tombstones. One request got `503 Retry-After` (deadlock retry budget
   exhausted under contention); phones retry it automatically, nothing was
   half-written.

## 3. Rehearse on the real backup (do this before production)

On your Windows PC, with the local MySQL 8 server (not the production server):

```powershell
cd C:\Projects\inventaire\release-build\backend   # a clone of this branch, composer install done
.\tools\migration-rehearsal\rehearse.ps1 -Dump "C:\path\to\zakawatt_inventaire.sql" -MysqlUser root -Database zakawatt_rehearsal
```

The script refuses a dump that contains `CREATE DATABASE`/`USE` and a
database name that already exists, imports the copy, records counts,
checksums, indexes and foreign keys, runs the migrations twice against that
database only (environment variables override `.env`; `.env` is neither read
for the database nor changed), runs `verify_after.sql`, and compares. Results
go to `rehearsal-<timestamp>\` (git-ignored; counts and checksums only).

Expected: "Existing data identical", only index additions, `lines_ =
distinct_seq`, `null_seq = 0`, `counter = max_seq`, `qr_without_product = 0`.
Send the `verify.txt` / `migrate.txt` output (no data) if anything differs.

Keep the dump out of every Git folder; never attach it to a chat. Delete the
rehearsal database when done: `DROP DATABASE zakawatt_rehearsal;`.

## 4. Production checks (read-only, after `migrate --force`)

```sql
SELECT COUNT(*) FROM invontaie;                                   -- same as before
SELECT COUNT(*), COUNT(DISTINCT inv_seq), MAX(inv_seq), SUM(inv_seq IS NULL) FROM invontaie;
SELECT value FROM sync_sequences WHERE name = 'invontaie';        -- = MAX(inv_seq)
SELECT COUNT(*) FROM gestqr;                                      -- same as before
```

Later, at any time: `COUNT(*) = COUNT(DISTINCT inv_seq)` and the counter is
`>= MAX(inv_seq)`.

## 5. Rollback

Code only (see the runbook). The new columns/tables have defaults and are
ignored by the previous code. Do not drop them and do not restore the dump
over live data.
