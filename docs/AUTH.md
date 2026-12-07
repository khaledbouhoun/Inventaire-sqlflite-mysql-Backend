# Authentication, permissions and deployment

## Who is who

| Layer | Header | What it proves |
|---|---|---|
| `api.key` | `X-API-KEY` | Nothing about the person. It is compiled into the apps and only filters casual traffic. |
| `employee` | `Authorization: Bearer <token>` | The employee, through a personal Sanctum token issued at login. |
| `admin` | Bearer token of a user with `usr_role = admin` | An administrator. |

The server never trusts `inv_usr_no` or `gqr_usr_no` sent by a client. When
either is present, it must be the token's employee, otherwise the server
answers **403** `forbidden_employee`. When it is missing, the token's
employee is used.

### Tokens

* `POST /api/user/login` with `usr_nom`, `usr_pas` and **`device_name`**
  returns these fields: `token`, `token_type`, `expires_at`, `usr_role`,
  and the emplacement and round with their names. Without `device_name`
  (old APKs) the answer is unchanged and carries no token.
* There is one token per employee and device name. A new login on the same
  phone replaces the previous token.
* Tokens expire after `SANCTUM_EXPIRATION` minutes (default 30 days).
* Tokens are revoked by `POST /api/user/logout`, and when an administrator
  changes the employee's password or role (every session of that employee
  ends).
* An expired or revoked token gets **401** `invalid_token`. A request
  without any token gets **401** `token_required`. The apps then ask the
  employee to log in again; their local data is kept.

### Permissions

| Action | Employee | Administrator |
|---|---|---|
| Read/write **their own** inventory lines and QR records | yes | yes (all) |
| Read another employee's lines/QR | **403** | yes |
| Change a product's `prd_qr` | yes | yes |
| Other product changes, imports, deletions | **403** `admin_required` | yes |
| Correct an inventory line (`POST /invontaies/{id}`), delete one | **403** | yes |
| Register users, change passwords/roles, list users with assignments | **403** | yes |
| Emplacements/rounds: create, update, delete | **403** | yes |
| `GET /user/directory` (names only, login screen) | yes, with the key only | yes |
| `GET /user/me` | yes | yes |

### Rate limits (per minute)

| Limit | Default | Env variable |
|---|---|---|
| Per employee | 300 | `RATE_LIMIT_PER_USER` |
| Per device (`X-Device-Id` + IP) | 300 | `RATE_LIMIT_PER_DEVICE` |
| Per IP | 600 | `RATE_LIMIT_PER_IP` |
| Login, per user name | 10 | `RATE_LIMIT_LOGIN_PER_USER` |
| Login, per IP | 60 | `RATE_LIMIT_LOGIN_PER_IP` |

When a limit is exceeded, the server answers **429** with `Retry-After`. The
mobile app stops its synchronization pass on the first 429 and sends nothing
before `Retry-After` has elapsed.

Use an atomic cache driver (`redis`, or `database`) in production. With
`file`, parallel requests can exceed a limit a little (measured: 329
requests accepted for a limit of 300 under 16 parallel workers).

## The legacy transition switch: `ALLOW_LEGACY_CLIENTS`

Version 1.0.0 APKs and the old back-office send the shared key only.

* `ALLOW_LEGACY_CLIENTS=false` (default, **secure**): such requests get 401
  `token_required`. Phones still running 1.0.0 **cannot upload any more.**
  Their data stays on the phone until it is updated to 1.1.0.
* `ALLOW_LEGACY_CLIENTS=true` (**transition only, insecure**): such requests
  are served with the old permissions. Every one is logged as
  `legacy_client_request` in `storage/logs`. Legacy uploads still cannot
  overwrite these lines:
  - an administrator correction: `correction_protected`;
  - a line written by an up-to-date phone: `upgrade_required`.

  The transition mode can never grant the admin role.

Production is secure only once the switch is **off**.

## Bootstrap the first administrator

Roles cannot be granted through the API with the shared key alone. On the
server:

```bash
php artisan inventory:set-role <usr_nom> admin
```

## Deployment sequence

The complete step-by-step procedure, with backup, checks and rollback, is
in `docs/DEPLOYMENT_RUNBOOK.md`.

The order matters, so that no phone ever has to be uninstalled. **Do not
roll back migrations.** They only add columns, tables and indexes, and a
rollback is never needed to recover.

1. **Back up** the database:
   `mysqldump --single-transaction <db> > backup_$(date +%F).sql`. Keep it.
2. **Check duplicates** (read-only): `php artisan inventory:duplicates`.
3. Deploy the backend code, then run
   `composer install --no-dev --optimize-autoloader`.
4. In `.env`:
   - set `ALLOW_LEGACY_CLIENTS=true` (transition);
   - set `SANCTUM_EXPIRATION`;
   - set `CACHE_DRIVER=redis` or `database`, if available.
5. Run `php artisan migrate --force`. The migrations only add:
   - `000001`/`000002`: revision columns, `inv_qte` (nullable, if missing),
     an `inv_uuid` index, and `pointage`/`invontaie` when they are missing;
   - `2026_12_07_000001`: `personal_access_tokens`, if missing;
   - `2026_12_07_000002`: `users.usr_role` (default `employee`);
   - `2026_12_07_000003`: `inv_corrected_at`, `inv_corrected_by`;
   - `2026_12_07_000004`: the unique identity index, **only if there are no
     duplicates**. Otherwise it logs a warning, skips the index and changes
     no row;
   - `2026_12_08_000001`: widens `products.prd_qr` to `TEXT utf8mb4` when the
     production column is shorter (see `docs/PRODUCTS_ENCODING.md`).
6. Clear and rebuild the caches: `php artisan config:cache && php artisan route:cache`.
7. **Create the administrators**:
   `php artisan inventory:set-role <name> admin`.
8. **Duplicates**, if step 5 skipped the index:
   1. Review the report: `php artisan inventory:duplicates`.
   2. Decide which copy is correct. The newest one is kept by default.
   3. Run `php artisan inventory:duplicates --archive --confirm`. Older
      copies are **moved** to `invontaie_duplicates_archive`, never
      deleted.
   4. Create the index: `php artisan inventory:identity-index`.
9. Distribute the **new back-office** (administrator sign-in).
10. Distribute **APK 1.1.0+2**, signed as described in the app's
    `docs/RELEASE_SIGNING.md`. On each phone still running 1.0.0, follow
    these steps in order:
    1. **Before** updating, let 1.0.0 send everything (0 pending).
    2. Install 1.1.0 as an update, without uninstalling.
    3. The employee logs in.
11. When every phone and the back-office run the new versions, set
    `ALLOW_LEGACY_CLIENTS=false` and run `php artisan config:cache`. Check
    in the logs that `legacy_client_request` no longer appears first.

## Verification performed (MariaDB 10.11, in a test container)

**Production-shaped copy.** The checks used these steps:

1. Built the schema with the pre-sync migrations, plus `invontaie` exactly as
   in `invontaie.sql`, without `inv_qte`.
2. Loaded 300,050 rows, including 40 duplicate identity groups and invalid
   expressions.
3. Ran `migrate`.

Results:

* the checksum of every original column was identical before and after;
* the index was skipped with a warning;
* the migration is idempotent;
* the report and `--archive` without `--confirm` change nothing;
* the archive moved 50 rows, and kept plus archive equals the original
  checksum;
* the index was created afterwards.

**Concurrency, 16 PHP workers, real tokens:**

* 12 phones creating the same line: 1 `created`, 11 `stale_revision`;
* 12 updates on the same revision: 1 `updated`, 11 `stale_revision`;
* 12 replays of one request: 1 `created`, 11 `already_applied`;
* no token: 401;
* another employee's token: 403;
* admin corrections racing with updates: no error.

There were **0 HTTP 500s**, and exactly one line per identity.

**Rate limit.** Employee A received 429 with `Retry-After: 59` while
employee B was unaffected.

**Deadlock retry.** Real deadlocks did not occur in these runs.
`tests/Feature/DeadlockRetryTest.php` simulates MySQL error 1213:

* the write is retried;
* a persistent deadlock gives 503 with `Retry-After` and writes nothing.
