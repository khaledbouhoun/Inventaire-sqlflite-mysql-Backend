# Products: `prd_qr` length and French characters

## Production error 1: `SQLSTATE[22001] Data too long for column 'prd_qr'`

### Root cause

When a product's QR is scanned, the mobile app stores this value in
`prd_qr` (`lib/controoler/qr_controller.dart`):

```
"<prd_no> / <designation>"
```

`prd_nom` (the designation) can hold up to 255 characters, so `prd_qr` can be
longer than 255. The migration in Git always created `prd_qr` as `TEXT`
(64 KB), but the production column is evidently a `VARCHAR(255)`, created by
hand like the `invontaie` table. MySQL strict mode then refuses the update in
`ProductController@update`.

This was reproduced on MariaDB 10.11 with a `VARCHAR(255) latin1` column:
`ERROR 1406 (22001): Data too long for column 'prd_qr'`.

### Design issue (documented, not changed)

`prd_qr` is used for two things:

* a QR identifier;
* the product description, because the app searches by QR and splits the
  value on `/`.

Cleaner designs would be a separate column, or storing the code only.
Either would change the API for every installed APK, so the format is kept
as it is. The server now stores the value **whole**.

### Fix

* Migration `2026_12_08_000001_widen_products_prd_qr_to_text`:
  * Only on MySQL/MariaDB, and only when the column is not already
    `TEXT`/`MEDIUMTEXT`/`LONGTEXT` in utf8mb4. On fresh installs it does
    nothing.
  * It runs `ALTER TABLE products MODIFY prd_qr TEXT CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci NULL`. This widening is lossless: every
    character of latin1 or utf8 exists in utf8mb4. The data checksum was
    verified identical on 20,002 rows.
  * If an index uses `prd_qr`, the migration **stops before changing
    anything** and names the index. See "If the migration stops" below.
  * `down()` does nothing, because narrowing the column could cut data.
* Validation in `store`/`update`, with the rule `App\Rules\Utf8Text`:
  * `prd_qr` must be valid UTF-8 and at most 65,535 **bytes**.
  * Otherwise the answer is **422** and nothing is saved.
  * The value is never truncated, and invalid bytes are never "repaired"
    (no `utf8_encode`, `utf8_decode` or `iconv //IGNORE`).
  * `prd_nom` keeps `max:255` characters and must be valid UTF-8.
* An update that does not send `prd_qr`, such as an admin changing only the
  quantity, no longer erases the recorded QR.

## Corrupted French characters (é è à ç œ)

### Source

Excel on a French Windows saves "CSV (séparateur: point-virgule)" in
**Windows-1252**, where `é` is the single byte `0xE9`. The import read every
file as UTF-8, so these bytes became `?` or `�`.

A second, independent source of the "Ã©" form of corruption is a table or
column in `latin1` read through a `utf8` connection, or the reverse. The
application connection is utf8mb4 (`config/database.php`: charset
`utf8mb4`, collation `utf8mb4_unicode_ci`, strict mode). Check the production
tables with the SQL below.

### Fix

`ProductsImport::detectEncoding()` checks the whole file:

| File | Result |
|---|---|
| Valid UTF-8, with or without BOM | imported as UTF-8 |
| Not UTF-8, but every byte is defined in Windows-1252 | imported **as Windows-1252** (PhpSpreadsheet converts it losslessly) |
| Anything else (undefined bytes, UTF-16) | refused with **422**, asking for "CSV UTF-8" |

The import also changed in two ways:

* A row whose designation has more than 255 characters, or whose characters
  are invalid, is reported `failed` with the reason. It is never cut.
* A database error on a row is reported for that row. Before, the row was
  listed as "Created successfully" even when its insert failed.

The 500 answer no longer sends the exception message, which can contain SQL
and row data. It is logged instead.

## SQL checks on the production database (read-only)

Run these before migrating, and keep the output:

```sql
-- Server and connection character sets
SHOW VARIABLES LIKE 'character_set%';
SHOW VARIABLES LIKE 'collation%';

-- Database default
SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME
FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE();

-- Tables
SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE();

-- Text columns that are not utf8mb4
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND CHARACTER_SET_NAME IS NOT NULL
  AND CHARACTER_SET_NAME <> 'utf8mb4';

-- The prd_qr column and any index on it
SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'prd_qr';
SELECT INDEX_NAME, SUB_PART FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'prd_qr';

-- Values already near the old limit
SELECT COUNT(*) AS at_255 FROM products WHERE CHAR_LENGTH(prd_qr) >= 255;

-- Designations that already contain mojibake (double-encoded UTF-8)
SELECT prd_no, prd_nom FROM products
WHERE prd_nom LIKE '%Ã%' OR prd_nom LIKE '%Â%' OR prd_nom LIKE '%�%' LIMIT 50;
```

Rows found by the last query were already damaged when they were imported.
The migration does not change them. Repair them only after review, by
importing the original file again (now decoded correctly) or by fixing them
by hand. **No automatic conversion is applied** to existing data.

### If the migration stops: "prd_qr is used by index(es)"

`TEXT` cannot be indexed without a prefix length. Choose one of these:

```sql
-- keep a prefix index (searches by the start of the value keep working)
ALTER TABLE products DROP INDEX <name>, ADD INDEX <name> (prd_qr(191));
```

or drop the index. Then run `php artisan migrate --force` again. Neither
option changes any row.

### Other `varchar(255)` text columns

If the checks above show other `latin1` or `utf8` (3-byte) columns, convert
them only after a backup and review:

```sql
ALTER TABLE <t> MODIFY <col> <same type> CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

This is lossless for correctly stored data. It is **not** applied
automatically, because a column that already holds mojibake would keep it,
and the decision belongs to the operator.
