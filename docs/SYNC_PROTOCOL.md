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

## `POST /api/gestqr/generate` — one QR generation in one request

Generating a QR on the phone changes two things: the product's QR value
(`products.prd_qr`) and the employee's QR record (`gestqr`). Phones used to
send them as two requests (`POST /api/products/{prd_no}` then
`POST /api/gestqr`), so one could succeed and the other fail. This endpoint
writes both in **one database transaction**: both are stored, or neither.

Body: `gqr_lemp_no`, `gqr_prd_no`, `prd_qr` (required), `gqr_usr_no`
(optional, taken from the token), `gqr_date` (optional).

| Answer | Meaning |
|---|---|
| **201** `code: created` | Record created and `prd_qr` stored. `data` is the record with the server `gqr_no`; `product` is `{prd_no, prd_qr}`. |
| **409** `code: duplicate` | The (emplacement, user, product) record already existed: same contract as `POST /api/gestqr`, `data` is the existing record. `prd_qr` **is still stored**, so a retry after a lost answer, or a generation half sent by an older app, ends complete. |
| 403 `forbidden_employee` | `gqr_usr_no` is not the authenticated employee. Nothing written. |
| 422 | Unknown emplacement / product, missing or invalid `prd_qr`. Nothing written. |
| 503 `busy` / 500 | Retryable; nothing written. |

Idempotent: repeating the request never creates a second record. Same
middleware as the other routes (`api.key` + `employee`), so the legacy
transition switch applies the same way.

The two former endpoints are unchanged: 1.0.0 / 1.1.0 phones keep using
them, and newer phones use them for leftovers (a value alone, a record
alone) and against a server without this endpoint (404).

## Deletions, tombstones and the change feed

MySQL is the source of truth. A phone's SQLite copy never overrides a newer
server state, and a deletion made on the server reaches every phone.

### Tombstones (migration `2026_12_09_000001`)

`DELETE /api/invontaies/{id}` (administrator) does **not** remove the row.
It sets `inv_deleted_at` / `inv_deleted_by`, increments `inv_rev` and gives
the row a new `inv_seq`. The row keeps its identity, its last quantity and
its `inv_uuid`.

* Lists (`index`, `filtering`) and `show` hide tombstones (`show` → 404).
* `DELETE` is idempotent: a second call answers 200 `code: already_deleted`.
  An optional `base_rev` refuses the deletion of a line that changed since
  the administrator saw it (409 `stale_revision`).
* `POST /api/invontaies/{id}/restore` (administrator) restores a tombstone.
* Tombstones are kept forever (no purge). A phone that stays offline for
  months still receives every deletion. Purging would need a retention
  window plus a forced full resync of older cursors; it is not implemented.

### Change sequence

`sync_sequences` holds one counter row (`invontaie`). Every write of a line
(create, update, correction, deletion, restore) takes the next value **inside
its transaction** and stores it in `inv_seq`. The counter row lock
serializes these commits, so a value is visible only after every smaller
value is visible. A reader that remembers "the largest `inv_seq` I have
seen" therefore never skips a change. This was checked with 16 concurrent
writers and a concurrent reader on MariaDB: 0 duplicate values, 0 missed
changes.

Cost: writes to inventory lines are serialized on that row. Each transaction
is short (one row), so this is acceptable at the current volume.

### `GET /api/invontaies/changes?since=<n>&limit=<m>`

Returns the lines with `inv_seq > since`, ordered by `inv_seq`, **tombstones
included**:

```json
{ "data": [ { "inv_no": 12, "inv_rev": 3, "inv_seq": 901, "inv_deleted": true, ... } ],
  "next_since": 901, "has_more": false }
```

* `limit`: 1–1000, default 500.
* Employee token: only their own lines. Administrator: all lines, or one
  employee with `usr_no`.
* `next_since` is the `inv_seq` of the last row returned (or `since` if
  none). The client stores it **after** it has applied the page.

### Writer rules for deletions (`InventoryWriter::decide`)

| Server state | Request | Answer |
|---|---|---|
| Tombstone | new count: revision-aware, no `base_no`, `base_rev` null or 0, `inv_uuid` ≠ the deleted line's | stored again with the new value, 201 `code: created` |
| Tombstone | anything else (edit of the deleted line, any `base_rev`, replay, legacy client) | 409 `code: deleted_on_server`, `server` = tombstone |
| No line | revision-aware, `base_rev > 0` **and** `base_no` | 409 `deleted_on_server`, `server.inv_rev: null` (deleted outside the API) |
| No line | `base_rev` null or 0, or no `base_no` | created, 201 |
| Live line, `inv_no ≠ base_no` | revision-aware | 409 `stale_revision` (the line was deleted and replaced) |

`base_no` is the server `inv_no` the phone last saw. It is required for the
"no line" rule because phones migrated from 1.0.0 carry `inv_rev = 1` on
records that were never uploaded.

Since 2026-12-09 an administrator's deletion is final for the phones: a
value based on the deleted line (an edit made offline, or the tombstone's
`inv_rev` sent back as `base_rev`) never revives it. The phone drops its
value (kept in its conflict history) and only the administrator can restore
the line (`POST /invontaies/{id}/restore`). A product counted again from
scratch after the deletion is a new count and is stored. The tombstone keeps
`inv_uuid` so a replay of the deleted line's own uploads is told apart from a
new count; a restore clears it. After a deletion outside the API (no row),
`base_rev = 0` still recreates the line.

### Catalog deletions: 409 `in_use`

Deleting a product, an emplacement or a round that is still referenced is
refused, and nothing is changed:

```json
{ "status": "error", "code": "in_use", "message": "...", "usage": { "invontaie": 4, "gestqr": 1 } }
```

| Item | References counted |
|---|---|
| Product | live inventory lines, QR records |
| Emplacement | live inventory lines, QR records, users (`usr_lemp`) |
| Round | live inventory lines, users (`usr_pntg`) |

Before this change, a product deletion cascade-deleted its QR records and
left orphaned inventory lines whose identity disappeared from the lists.

### Known limits

* A row deleted by hand in SQL has no tombstone. The feed cannot announce
  it. It is detected when a phone uploads an edit with `base_no` (409
  `deleted_on_server`), or when the phone refreshes that inventory screen.
  **Delete lines through the API (or the back-office), not in SQL.**
* A first upload that was never confirmed (no `base_no` yet) and is replayed
  after a hard SQL delete is created again. With tombstones this cannot
  happen.
* QR records (`gestqr`) and product QR values have no tombstones.
* Phones 1.0.0 and 1.1.0 do not read the feed. A deleted line stays on those
  phones until the screen is refreshed; their edits to it are refused with
  409 and stay visible as failed.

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
- `RemoteDeletionTest.php` (tombstones, feed, restore, `in_use`)
- `tests/Unit/QuantityExpressionTest.php`

The migrations and concurrency were also checked on MariaDB 10.11 with
production-like data (see AUTH.md).
