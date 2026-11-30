# Architecture

This document explains how the Inventaire API is organized and why. For setup instructions, see the [README](README.md). For individual endpoints, see [docs/API.md](docs/API.md).

## Overview

The project is a stateless JSON API built on Laravel 10. It has no web UI. Its only client is a mobile inventory app, which calls the API over HTTP. The server owns the shared, central data (catalogue, locations, users, counts), and every device reads and writes through the API.

```mermaid
flowchart TB
    subgraph Client
      A[Mobile inventory app]
    end
    subgraph Server["Laravel application"]
      direction TB
      R[routes/api.php]
      subgraph MW["Middleware (api group + alias)"]
        T[ThrottleRequests 60/min]
        K[CheckApiKey<br/>X-API-KEY]
        G[GzipResponse]
      end
      subgraph C[Controllers]
        PC[ProductController]
        UC[UserController]
        LC[LemplacementController]
        PoC[PointageController]
        GC[GestQrController]
        IC[InvontaieController]
      end
      IMP[Imports/ProductsImport]
      M[Eloquent models]
      QB[Query builder joins]
    end
    DB[(MySQL)]

    A --> R --> T --> K --> C
    C --> G --> A
    PC --> IMP --> M
    C --> M --> DB
    C --> QB --> DB
```

## Layers

| Layer | Location | Responsibility |
|---|---|---|
| Routing | `routes/api.php` | Every route sits in one group behind the `api.key` middleware, under the `/api` prefix (see `RouteServiceProvider`). |
| Middleware | `app/Http/Middleware` | `CheckApiKey` compares `X-API-KEY` with `config('app.api_key')` using `hash_equals`. `GzipResponse` compresses JSON bodies of 1 KB or more. The `api` group also applies rate limiting. |
| Controllers | `app/Http/Controllers` | Validation, queries and response shaping. There is no separate service layer; each controller is small and owns one table. |
| Import | `app/Imports/ProductsImport.php` | Reads a CSV in chunks of 1,000 rows, creates or updates products, and collects a result for each row. |
| Models | `app/Models` | Eloquent models that map the legacy table and column names (custom primary keys, no timestamps). |
| Schema | `database/migrations` | The full schema plus a MySQL-specific migration for performance indexes. |

## Data model

Table and column names follow a short French prefix convention (`prd_` product, `lemp_` emplacement/location, `pntg_` pointage/counting session, `usr_` user, `gqr_` QR assignment, `inv_` inventory count).

```mermaid
erDiagram
    products {
        string prd_no PK "article code (string, keeps leading zeros)"
        string prd_nom
        decimal prd_qte "expected quantity, nullable"
        text prd_qr "QR code value, nullable"
    }
    lemplacement {
        bigint lemp_no PK
        string lemp_nom
    }
    pointage {
        bigint pntg_no PK
        string pntg_nom
    }
    users {
        bigint usr_no PK
        string usr_nom
        string usr_pas "bcrypt hash"
        int usr_pntg "current session"
        bigint usr_lemp "current location"
    }
    gestqr {
        int gqr_no PK "per (location,user) counter"
        bigint gqr_lemp_no PK, FK
        bigint gqr_usr_no PK, FK
        string gqr_prd_no FK
        datetime gqr_date
    }
    invontaie {
        bigint inv_no PK
        bigint inv_lemp_no
        bigint inv_pntg_no
        bigint inv_usr_no
        string inv_prd_no
        string inv_exp
        decimal inv_qte
        datetime inv_date
    }

    lemplacement ||--o{ users : "assigned to"
    pointage ||--o{ users : "assigned to"
    lemplacement ||--o{ gestqr : ""
    users ||--o{ gestqr : ""
    products ||--o{ gestqr : ""
    lemplacement ||--o{ invontaie : ""
    pointage ||--o{ invontaie : ""
    users ||--o{ invontaie : ""
    products ||--o{ invontaie : ""
```

Notes:

- Only `gestqr` has database-level foreign keys (`ON DELETE CASCADE`). Deleting a location, user or product removes its QR assignments. All other relations exist only at the Eloquent level.
- `gestqr` has a composite primary key `(gqr_lemp_no, gqr_usr_no, gqr_no)`. Eloquent does not support composite keys, so the model sets `$primaryKey = null`, and the controller updates and deletes rows with explicit `where` clauses.
- `invontaie` is logically unique on `(inv_lemp_no, inv_pntg_no, inv_usr_no, inv_prd_no)`. This is enforced in application code with `updateOrCreate`, not by a database constraint.

## Request flow examples

### Recording a count

```mermaid
sequenceDiagram
    participant App
    participant API as InvontaieController@store
    participant DB as MySQL
    App->>API: POST /api/invontaies (X-API-KEY, location, session, user, product, qty)
    API->>API: validate
    API->>DB: updateOrCreate on (lemp, pntg, usr, prd)
    DB-->>API: row
    API-->>App: 200 {status, message, data}
```

### Assigning a QR-scanned product (concurrency-safe numbering)

```mermaid
sequenceDiagram
    participant App
    participant API as GestQrController@store
    participant DB as MySQL
    App->>API: POST /api/gestqr
    API->>API: validate (exists: location, user, product)
    API->>DB: BEGIN
    API->>DB: SELECT MAX(gqr_no) … FOR UPDATE
    API->>DB: duplicate check (lemp, usr, prd)
    alt already exists
        API->>DB: ROLLBACK
        API-->>App: 409 Conflict
    else new
        API->>DB: INSERT gqr_no = max + 1
        API->>DB: COMMIT
        API-->>App: 201 Created
    end
```

### CSV product import

`POST /api/products/import` accepts a CSV file and optional header names (`code_column`, `designation_column`, `qte_column`; the defaults are `code`, `designation` and `qte`). The importer:

1. Finds the code column while it binds the heading row, and forces every value in that column to a **string**, so codes like `000123` keep their leading zeros.
2. Slugifies the configured header names the same way the heading row is slugified, so `Désignation` matches `designation`.
3. Normalizes quantities: `"12,5"` becomes `12.5`, values are rounded to 2 decimals, and non-numeric values become `null`.
4. Compares each row with the existing product and records `success` (created), `updated` (name or quantity changed), `skipped` (identical) or `failed` (missing code or name, or an exception).

## Authentication and authorization

```mermaid
flowchart LR
    Req[Request] --> H{X-API-KEY header<br/>present and equal to<br/>APP_API_KEY?}
    H -- no --> E[401 JSON error]
    H -- yes --> Ctl[Controller]
```

- One shared key authenticates the **client application**, not individual users.
- `POST /api/user/login` checks the username and bcrypt password and returns the user's profile. It **does not issue a session or token**, and `logout` is a no-op. Per-user identity is therefore trusted from the client. Sanctum is installed and `User` uses `HasApiTokens`, but no tokens are created.
- If `APP_API_KEY` is unset, the middleware rejects every request (it fails closed).

See [SECURITY.md](SECURITY.md) for the consequences and recommended hardening.

## Technical decisions

| Decision | Rationale |
|---|---|
| Query-builder joins on list endpoints (`gestqr`, `invontaie`, `products`) | They replace Eloquent eager loading and accessor calls with one SQL query per request. The controllers cast values by hand so the JSON types stay the same as before. |
| Gzip middleware for JSON of 1 KB or more | Product and inventory lists are large and travel over mobile networks. The middleware does nothing if PHP output compression is already active, or if the response is streamed or already encoded. |
| Idempotent `POST /invontaies` | The mobile client can safely resend a count, for example after a network retry, without creating duplicates. |
| Performance-index migration checks `information_schema` | It adds an index only when no index already starts with that column, so it is safe to run on hand-built production schemas. This makes the migration MySQL-specific. |
| `POST` for updates (`POST /resource/{id}`) | The client uses `POST` for updates instead of `PUT`/`PATCH`. This is kept for compatibility. |

## Known limitations

- `InvontaieController::filtering()` (a pivot of counted quantities per session for each product) is implemented but has **no route**.
- `GET /api/gestqr` returns `404` with an empty array when nothing matches, instead of `200 []`.
- `GET /api/products/search/{q}` returns the debugging fields `org` and `triming` along with `data` and `count`.
- `inv_exp` is a required free-text field; its business meaning is defined by the client app.
