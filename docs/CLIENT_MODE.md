# Client mode: QR labels or existing barcodes

Setting `client_mode` (table `app_settings`), chosen by an administrator in
the Windows app (Paramètres > Type de client):

| Mode | Phones | API |
|------|--------|-----|
| `qr` (default) | "Génération Code QR" shown; employees print QR labels and scan them | unchanged |
| `barcode` | QR generation hidden; employees scan the barcode already on the product | employees get **422 `qr_generation_disabled`** on `POST /api/gestqr`, `POST /api/gestqr/generate` and `POST /api/products/{prd_no}` with `prd_qr` |

422 (not 403) is deliberate: installed phones treat an unknown 403 as a
rejected session and stop syncing. A 422 marks only that QR record as
refused ("À vérifier"); inventory lines keep syncing.

## Endpoints

* `GET /api/settings` (any logged-in user): `{"client_mode":"qr","qr_generation":true}`
* `POST /api/settings` (admin): `{"client_mode":"barcode"}`

## Barcodes

* Column `products.prd_barcode` (VARCHAR 191, nullable, indexed), returned by
  `GET /api/products`, `/products/limit`, `/products/{no}` and matched by
  `/products/search`.
* Import: `POST /api/products/import` accepts `barcode_column` (header name,
  like `code_column`). The column is read as text, so leading zeros and
  13-digit EAN codes are kept. An empty cell keeps the current barcode. A
  barcode already used by another product fails that row. If the header is
  not in the file, the answer has `warnings`.
* Admin: `POST /api/products/{no}` with `prd_barcode` (409 `barcode_taken`
  if another product has it; empty string removes it).

Migration `2026_12_10_000001_add_barcode_and_client_settings` is additive
(new nullable column, new table).
