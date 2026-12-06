# Mobile synchronization protocol

The mobile app works offline (SQLite) and uploads records later. This page
describes the server side of that contract. The full client-side rules are in
the app repository, in `docs/SYNC.md`.

## Authentication — `CheckApiKey`

| Situation | Status | `code` |
|---|---|---|
| Header missing or empty | 401 | `missing_api_key` |
| Wrong key, e.g. after a rotation | 401 | `invalid_api_key` |
| `APP_API_KEY` not set on the server | 500 | `server_api_key_missing` |

The `message` text did not change, so older clients keep working. The key is
compiled into the APK and is therefore **not** a user identity. The app repo's
`SECURITY.md` describes moving to per-user Sanctum tokens.

## `POST /api/invontaies` — conflict-safe upsert

Identity: `(inv_lemp_no, inv_pntg_no, inv_usr_no, inv_prd_no)`, that is
emplacement + round + user + product.

Request fields added by the new app (all optional, so older APKs keep working):

| Field | Meaning |
|---|---|
| `inv_uuid` | Stable id of the phone's local record |
| `inv_client_rev` | Local edit counter (1, 2, 3…) |
| `base_rev` | Server revision (`inv_rev`) the edit was based on; `null` if the phone never saw one |

Server columns added by migration `2026_12_06_000002`: `inv_rev` (default 1),
`inv_uuid`, `inv_client_rev`, `inv_updated_at`.

Decision, taken inside a transaction with a row lock (`lockForUpdate`):

1. No line yet: created with `inv_rev = 1`. Response **201** `code: created`.
2. Same `inv_uuid` as the last writer:
   - a newer `inv_client_rev` is applied, `inv_rev + 1`. Response **200** `updated`.
   - an equal or older one is a retry or a late arrival and changes nothing.
     Response **200** `already_applied`.
3. Another writer and `base_rev == inv_rev`: applied. Response **200** `updated`.
4. Otherwise the server answers **409** `code: stale_revision` with `data` set
   to the current line. The phone keeps its value and asks the employee.
5. Legacy client (no `inv_uuid`): last-write-wins as before, **unless** a
   revision-aware client wrote the line. In that case the server answers 409.

Device timestamps (`inv_date`) are never used to choose a winner.

Validation now also checks that the emplacement, round, user and product
exist. A deleted product gives **422** with `errors.inv_prd_no`.

Every response's `data` contains `inv_no`, `inv_rev`, `inv_uuid`,
`inv_client_rev` and the values. `GET /api/invontaies` also returns `inv_rev`.

`POST /api/invontaies/{id}` (back-office correction) now really updates the
line. Before, implicit binding never matched and nothing was saved. It accepts
an optional `inv_qte`, increments `inv_rev` and clears `inv_uuid`, so a phone
holding an older value gets a 409 instead of overwriting the correction.

## `POST /api/gestqr`

- **201**: `data` contains the record, with the **server-assigned** `gqr_no`.
  The phone adopts that number; its own number is only provisional.
- **409** `code: duplicate`: the (emplacement, user, product) record already
  exists. `data` now contains that record, so a phone retrying an upload after
  a timeout can check it and mark its copy synchronized.
- Unexpected database errors now return **500** (retryable) instead of 400.
- `GET /api/gestqr/{lemp}/{usr}` still answers **404** "Record not found" when
  the list is empty. The contract is unchanged; the app treats it as an empty
  list.

## Deployment

1. Back up the database:
   `mysqldump --single-transaction <db> > backup_$(date +%F).sql`
2. Deploy the code, then run `composer install --no-dev --optimize-autoloader`.
3. Run `php artisan migrate --force`. The migrations only add things:
   - `2026_12_06_000001` creates `pointage` / `invontaie` **only if missing**,
     which applies to fresh installs. Production tables are not touched.
   - `2026_12_06_000002` adds the revision columns and an `inv_uuid` index.
     It adds the unique identity index only if no duplicate lines exist. If
     there are duplicates, it logs a warning in `storage/logs/laravel.log`,
     skips the index and deletes nothing.
4. Clear the caches: `php artisan config:clear && php artisan route:clear`,
   or the matching `:cache` commands in production.

Order: deploy the server **before** distributing the new APK. Either order is
safe for the data: the new APK works against the old server with
last-write-wins, and old APKs work against the new server. Conflict
protection is only active once both are updated.

To check for duplicates before migrating:

```sql
SELECT inv_lemp_no, inv_pntg_no, inv_usr_no, inv_prd_no, COUNT(*) n
FROM invontaie GROUP BY 1,2,3,4 HAVING n > 1;
```

## Tests

```bash
php artisan test        # SQLite in memory (phpunit.xml)
```

`tests/Feature/InventorySyncTest.php`, `GestQrSyncTest.php` and
`ApiKeyTest.php` cover these rules. The suite was also run against MariaDB
10.11.
