# Production deployment runbook

Branch to deploy: `claude/zealous-mendel-y1wava` (backend). It contains
`origin/main`. It does **not** contain `origin/chore/repo-finalization`.
Both branches' migrations were tested in either order and are compatible;
see "Before you start".

Never run any of these: `migrate:fresh`, `migrate:reset`,
`migrate:rollback`, `db:wipe`, or any `DROP`/`TRUNCATE`/`DELETE` on
production tables.

Each step says what to check. **Stop at the first unexpected result.**

## 0. Before you start (read-only)

```bash
cd <production directory>            # the directory that holds .env and artisan
git status && git log --oneline -1   # record the current commit: ROLLBACK_COMMIT
git branch --show-current            # which branch production runs
php -v                               # must be >= 8.2 (required by composer.lock)
php artisan migrate:status           # record it; no "Pending" is expected
```

Then answer these questions.

* Does `git status` show local edits? The production
  `app/Http/Controllers/PointageController.php` declares `class
  ProductController`, which Git does not contain. Copy every modified file
  aside (`git diff > ~/pre-deploy-local-changes.patch`), then review it.
* Which branch is deployed? If it is `chore/repo-finalization`, its
  migrations `2025_11_18_121040_pointage` and `2025_11_18_121100_invontaie`
  are already recorded. That is fine: the new migrations check every table
  and column before creating it.

Run the read-only SQL checks from `docs/PRODUCTS_ENCODING.md` (character sets,
`prd_qr` type, any index on `prd_qr`) and from `docs/AUTH.md`
(`php artisan inventory:duplicates`, once the code is deployed). Keep their
output.

## 1. Backup (mandatory)

```bash
STAMP=$(date +%F_%H%M)
mkdir -p ~/backups/$STAMP
mysqldump --single-transaction --routines --triggers --default-character-set=utf8mb4 \
  -u <user> -p <database> > ~/backups/$STAMP/db.sql
tar czf ~/backups/$STAMP/files.tgz --exclude=vendor --exclude=node_modules .   # code, .env, storage (uploads, logs)
cp .env ~/backups/$STAMP/env.backup
git rev-parse HEAD > ~/backups/$STAMP/commit.txt
ls -la ~/backups/$STAMP && tail -1 ~/backups/$STAMP/db.sql   # must end with "-- Dump completed"
```

Copy `~/backups/$STAMP` off the server. Keep it until the new version has
run for several weeks.

## 2. Deploy the code

```bash
php artisan down --retry=60          # optional; phones keep their data and retry
git fetch origin claude/zealous-mendel-y1wava
git checkout claude/zealous-mendel-y1wava      # if production had local edits, they were saved in step 0
git pull --ff-only origin claude/zealous-mendel-y1wava
composer install --no-dev --optimize-autoloader --no-interaction
```

`composer install` must not print `does not comply with psr-4`. If it does, a
file on the server does not match its class name (production error 2).

## 3. Configuration (`.env`)

```
ALLOW_LEGACY_CLIENTS=true      # transition: 1.0.0 phones can still send their data
SANCTUM_EXPIRATION=43200       # minutes (30 days)
CACHE_DRIVER=database          # or redis, so that rate limits are exact
DB_CHARSET=utf8mb4             # if set; config/database.php defaults to utf8mb4
```

If you use `CACHE_DRIVER=database`, the `cache` table must exist. Create it
with `php artisan cache:table` before the migration.

## 4. Migrate

```bash
php artisan migrate --force
```

Expected migrations, all additive:

| Migration | Effect |
|---|---|
| `2026_12_06_000001` | creates `pointage`/`invontaie` only if missing |
| `2026_12_06_000002` | revision columns, `inv_qte` if missing, `inv_uuid` index |
| `2026_12_07_000001` | `personal_access_tokens` if missing |
| `2026_12_07_000002` | `users.usr_role` (default `employee`) |
| `2026_12_07_000003` | `inv_corrected_at`, `inv_corrected_by` |
| `2026_12_07_000004` | unique identity index, **skipped with a warning if duplicates exist** (no row changed) |
| `2026_12_08_000001` | `products.prd_qr` to `TEXT utf8mb4` if it is shorter (fixes "Data too long") |
| `2026_12_09_000001` | tombstone columns `inv_deleted_at`/`inv_deleted_by`, `inv_seq` (backfilled from `inv_no`), table `sync_sequences`, two indexes. No row removed. About 2 s on 300,000 lines |

If `2026_12_08_000001` stops with "prd_qr is used by index(es)", nothing was
changed. Follow `docs/PRODUCTS_ENCODING.md`, then run the migration again.

Check the result:

```sql
SELECT COLUMN_TYPE, CHARACTER_SET_NAME FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='prd_qr';  -- text / utf8mb4
SELECT COUNT(*) FROM invontaie;   -- same count as before the migration
SELECT COUNT(*) FROM products;    -- same count as before
SELECT COUNT(*), COUNT(DISTINCT inv_seq), MAX(inv_seq) FROM invontaie;  -- count = distinct
SELECT value FROM sync_sequences WHERE name='invontaie';                -- = MAX(inv_seq)
```

## 5. Caches, administrators, start

```bash
php artisan config:cache && php artisan route:cache
php artisan inventory:set-role <admin name> admin     # for each back-office administrator
php artisan up
```

## 6. Verify

```bash
curl -s -H "X-API-KEY: $KEY" https://<host>/api/test                 # 200
curl -s -o /dev/null -w '%{http_code}\n' https://<host>/api/products   # 401 (no key)
curl -s -o /dev/null -w '%{http_code}\n' -H "X-API-KEY: $KEY" https://<host>/api/invontaies  # 200 during transition, 401 after
php artisan route:list | grep -c api/                                  # routes present
tail -n 100 storage/logs/laravel.log                                   # no new ERROR
```

Then check these by hand:

* **Back-office:** an administrator signs in. Lists, the import of a French
  CSV from Excel, and a correction of a line all work. A non-administrator
  is refused.
* **Phone 1.1.0:** sign-in, a count, then sync. Scan a product with a long
  designation: the QR is saved, and no "Data too long" appears in the log.
* **Phone 1.0.0, during the transition:** it can still send. The log shows
  `legacy_client_request`.

## 7. Duplicates and end of the transition

Follow `docs/AUTH.md`, steps 8 to 11: duplicates report, archive with
`--confirm`, then `inventory:identity-index`. When no phone runs 1.0.0, set
`ALLOW_LEGACY_CLIENTS=false`.

## Rollback (preserves data)

The new migrations only **add** columns, tables and indexes, and widen
`prd_qr`. The previous code ignores them, so **no database rollback is
needed or allowed**: do not run `migrate:rollback` and do not restore the
dump over live data. The dump would erase every count made since the
backup.

```bash
php artisan down
git checkout <ROLLBACK_COMMIT from step 0>
composer install --no-dev --optimize-autoloader --no-interaction
cp ~/backups/<STAMP>/env.backup .env       # only if .env was changed
php artisan config:cache && php artisan route:cache
php artisan up
```

After a code rollback, keep these consequences in mind:

* Phones 1.1.0 then receive no token, because the old code ignores
  `device_name`. Their uploads only work if the old code accepted the shared
  key alone. They keep everything pending locally and send it again once the
  new code is back. Nothing is lost on the phones.
* Rows written by the new version stay valid for the old code, because the
  extra columns have defaults.
* `prd_qr` stays `TEXT`. The old code accepts that column, and narrowing it
  could truncate values.

Restore the dump only if data was **damaged**, and then only into a
separate database (`<db>_restore`), to compare and copy back selected rows.
Never restore it over the live database.

## Android and Windows releases

Release order for remote deletions: **backend first**, then the APK and
Windows. A new APK against an old server gets 404 from
`/invontaies/changes` and simply skips the pull. An old APK against the new
server keeps working, but does not learn about deletions (see
`docs/SYNC_PROTOCOL.md`, "Known limits"). From this version on, delete
inventory lines with the API or the back-office, **never with SQL**: a row
removed in SQL leaves no tombstone.

* APK: `docs/RELEASE_SIGNING.md` in the app repository. It needs the
  permanent release key, and the original debug key for phones that run
  1.0.0. Never uninstall a phone that still has pending data.
* Windows: build on Windows with `flutter build windows --release
  --dart-define-from-file=config/env.json`. Keep a copy of the previous
  installer or build folder before you replace it.
