# API Reference

Base URL: `{APP_URL}/api`

## Conventions

- **Authentication.** Every request must send `X-API-KEY: <APP_API_KEY>`. Without it, the API returns `401 {"status":"error","message":"Unauthorized: Invalid or missing API key."}`.
- **Format.** Send `Accept: application/json` so validation errors come back as JSON (`422` with an `errors` object) instead of a redirect.
- **Updates use `POST`**, as in `POST /resource/{id}`, not `PUT` or `PATCH`.
- **Rate limit.** 60 requests per minute per IP. Over the limit, the API returns `429`.
- **Compression.** JSON responses of 1 KB or more are gzip-compressed when the request sends `Accept-Encoding: gzip`.
- **Dates.** `gestqr` dates are ISO-8601. `invontaie` dates use `Y-m-d H:i:s`.

---

## Health

| Method | Path | Response |
|---|---|---|
| GET | `/test` | `{"message":"API is working!"}` |

---

## Users: `/user`

| Method | Path | Body / params | Response |
|---|---|---|---|
| GET | `/user` | n/a | `[{usr_no, usr_nom, usr_pntg, usr_pntg_nom, usr_lemp, usr_lemp_nom}]` |
| POST | `/user/register` | `usr_nom`* string, `usr_pas`* string, `usr_pntg` int, `usr_lemp` int | `{message, user}` |
| POST | `/user/login` | `usr_nom`*, `usr_pas`* | `200 {usr_no, usr_nom, usr_pntg, usr_lemp}`, or `401 {"message":"Invalid credentials"}` |
| POST | `/user/logout` | n/a | `{"message":"Logged out successfully"}` (stateless, has no effect on the server) |
| POST | `/user/update` | `usr_no`* int, `usr_nom`* string, `usr_pas` string (at least 3 characters; the password is kept if empty), `usr_pntg` int, `usr_lemp` int | `{message, user}`, or `404` |

\* required

> **Note:** `usr_pntg` and `usr_lemp` are overwritten with whatever the request sends. If you omit them in `/user/update`, they are set to `null`.

---

## Products: `/products`

| Method | Path | Body / params | Response |
|---|---|---|---|
| GET | `/products` | n/a | `[{prd_no, prd_nom, prd_qte, prd_qr}]` (all products) |
| GET | `/products/limit` | query `limit` (1 to 1000, default 100), `offset` (≥ 0, default 0) | `{data: [...], total, offset, limit}` |
| GET | `/products/search/{query}` | Words separated by spaces; **every** word must appear in `prd_no` or `prd_nom` | `{org, triming, data: [...], count}` |
| GET | `/products/{prd_no}` | n/a | product, or `404` |
| POST | `/products` | `prd_no`* (unique), `prd_nom`*, `prd_qte` numeric, `prd_qr` string | `201` product |
| POST | `/products/{prd_no}` | `prd_qr`, `prd_qte` numeric | product, or `404` |
| DELETE | `/products/{prd_no}` | n/a | `{message}`, or `404` |
| POST | `/products/import` | multipart: `file`* (CSV), `code_column`, `designation_column`, `qte_column` | `201 {data: [{prd_no, prd_nom, prd_qte, reason, status}]}`, or `422` / `500` |

**Update behaviour.** `prd_qr` is always set to the value sent (`null` if it is missing). `prd_qte` changes only when the field is present in the request.

**Import statuses:** `success` (created), `updated` (name or quantity changed), `skipped` (identical), `failed` (missing code or designation, or an error).

Example:

```bash
curl -X POST "$URL/api/products/import" \
  -H "X-API-KEY: $KEY" -H "Accept: application/json" \
  -F "file=@products.csv" -F "code_column=Code Article" -F "designation_column=Désignation"
```

---

## Locations: `/lemplacements`

| Method | Path | Body | Response |
|---|---|---|---|
| GET | `/lemplacements` | n/a | `[{lemp_no, lemp_nom}]` |
| POST | `/lemplacements` | `lemp_nom`* | `{status, message, data}` |
| GET | `/lemplacements/{id}` | n/a | location including a `gestqrs` array, or `404` |
| POST | `/lemplacements/{id}` | `lemp_nom`* | `{status, message, data}`, or `404` |
| DELETE | `/lemplacements/{id}` | n/a | `{status, message}`, or `404`. **This cascades** and deletes the location's QR assignments. |

## Counting sessions: `/pointages`

| Method | Path | Body | Response |
|---|---|---|---|
| GET | `/pointages` | n/a | `[{pntg_no, pntg_nom}]` |
| POST | `/pointages` | `pntg_nom`* | `{status, message, data}` |
| GET | `/pointages/{id}` | n/a | session including a `users` array, or `404` |
| POST | `/pointages/{id}` | `pntg_nom`* | `{status, message, data}`, or `404` |
| DELETE | `/pointages/{id}` | n/a | `{status, message}`, or `404` |

---

## QR assignments: `/gestqr`

| Method | Path | Body / params | Response |
|---|---|---|---|
| GET | `/gestqr` | Optional query filters: `lemp_no`, `usr_no`, `prd_no`, `id_from`+`id_to` (range of `gqr_no`), `date_from`+`date_to` | `[{gqr_no, gqr_lemp_no, gqr_lemp_nom, gqr_usr_no, gqr_usr_nom, gqr_prd_no, gqr_prd_nom, gqr_prd_qr, gqr_date}]`. **Returns `404 []` when nothing matches.** |
| GET | `/gestqr/{lemp}/{usr}` | n/a | same shape, or `404` |
| POST | `/gestqr` | `gqr_lemp_no`*, `gqr_usr_no`*, `gqr_prd_no`* (each must exist), `gqr_date` | `201 {status, message, data}`, or **`409`** if the product is already assigned for that user and location |
| DELETE | `/gestqr/{lemp}/{usr}/{no}` | n/a | `{status, message}`, or `404` |

`gqr_no` is allocated per `(location, user)` pair, starting at 1.

---

## Inventory counts: `/invontaies`

| Method | Path | Body / params | Response |
|---|---|---|---|
| GET | `/invontaies` | Optional query filters: `lemp_no`, `usr_no`, `pntg_no`, `date_from`, `date_to` (dates are inclusive, compared on the date part) | `[{inv_no, inv_lemp_no, inv_lemp_nom, inv_pntg_no, inv_pntg_nom, inv_usr_no, inv_usr_nom, inv_prd_no, inv_prd_nom, inv_exp, inv_qte, inv_date}]` |
| POST | `/invontaies` | `inv_lemp_no`*, `inv_pntg_no`*, `inv_usr_no`* int; `inv_prd_no`*, `inv_exp`* string; `inv_qte`* numeric; `inv_date` date (defaults to now) | `{status, message, data}`. **Upsert** on (location, session, user, product). |
| GET | `/invontaies/{id}` | n/a | count, or `404` |
| POST | `/invontaies/{id}` | `inv_exp`* | `{message, data}`, or `404` |
| DELETE | `/invontaies/{id}` | n/a | `{status, message}`, or `404` |

> In `GET /invontaies`, the ids come from the joined tables. If a referenced location, session, user or product no longer exists, that id is returned as `null`.
