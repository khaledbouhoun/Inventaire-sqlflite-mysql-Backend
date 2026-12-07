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
compiled into the APK and is therefore **not** a user identity: it only
filters casual traffic. **Identity and permissions come from each employee's
personal Sanctum token**: see [AUTH.md](AUTH.md).

## `POST /api/invontaies` — conflict-safe upsert

Identity: `(inv_lemp_no, inv_pntg_no, inv_usr_no, inv_prd_no)`, that is
emplacement + round + user + product.

Request fields added by the new app (optional for legacy clients; with a
personal token `inv_uuid` and `inv_client_rev` are **required**):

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
5. Legacy client (no `inv_uuid`, only during the transition, see AUTH.md):
   last-write-wins as before, **except**:
   - the line was corrected by an administrator: **409** `correction_protected`;
   - a revision-aware client wrote the line: **409** `upgrade_required`.

Ownership: `inv_usr_no` must be the authenticated employee, otherwise
**403** `forbidden_employee`. When it is missing, it is taken from the token.

Busy database: deadlocks and lock timeouts are retried
(`INVENTORY_WRITE_ATTEMPTS`, default 3). If the database stays busy the
server answers **503** `code: busy` with `Retry-After`
(`INVENTORY_BUSY_RETRY_AFTER`, default 2 s). Nothing was written; the phone
waits and retries the same request.

Device timestamps (`inv_date`) are never used to choose a winner.

Validation now also checks that the emplacement, round, user and product
exist. A deleted product gives **422** with `errors.inv_prd_no`.
`inv_uuid` without `inv_client_rev` gives **422**. `inv_exp` must be a valid
quantity expression (numbers with `.` or `,`, `+ - * / ^`, parentheses), and
`inv_qte` must equal its value: otherwise **422** `invalid_expression` or
`quantity_mismatch`. The phone and the server use the same grammar
(`App\Services\QuantityExpression`).

Every response's `data` contains `inv_no`, `inv_rev`, `inv_uuid`,
`inv_client_rev` and the values. `GET /api/invontaies` also returns `inv_rev`.

`POST /api/invontaies/{id}` (back-office correction, **administrators only**)
updates the line, increments `inv_rev`, clears `inv_uuid`, and marks the line
corrected (`inv_corrected_at`, `inv_corrected_by`). Rules:

- `inv_exp` alone: `inv_qte` is recalculated from it;
- `inv_exp` + `inv_qte`: they must match (else 422);
- `inv_qte` alone: `inv_exp` becomes that number;
- invalid expression: 422, nothing changed;
- optional `base_rev`: 409 if the line changed since the administrator
  loaded it.

A phone holding an older value then gets a 409 instead of overwriting the
correction, and an old APK gets `correction_protected`. Responses and
`GET /api/invontaies` include `inv_updated_at`, `inv_corrected` and
`inv_corrected_at`.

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

See [AUTH.md](AUTH.md) for the full deployment sequence, which includes
personal tokens, roles, the legacy transition switch and duplicate handling.

Check for duplicate identities before migrating:

```sql
SELECT inv_lemp_no, inv_pntg_no, inv_usr_no, inv_prd_no, COUNT(*) n
FROM invontaie GROUP BY 1,2,3,4 HAVING n > 1;
```

## Tests

```bash
php artisan test        # SQLite in memory (phpunit.xml)
```

The rules are covered by these tests:

- `tests/Feature/InventorySyncTest.php`
- `SyncAuditTest.php`
- `AuthTest.php`
- `DeadlockRetryTest.php`
- `DuplicateIdentityTest.php`
- `GestQrSyncTest.php`
- `ApiKeyTest.php`
- `tests/Unit/QuantityExpressionTest.php`

The migrations and concurrency were also checked on MariaDB 10.11 with
production-like data (see AUTH.md).
