<?php

namespace App\Imports;

use App\Models\Product;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Illuminate\Support\Str;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Maatwebsite\Excel\Concerns\SkipsOnError;
use Throwable;

class ProductsImport extends DefaultValueBinder implements ToModel, WithHeadingRow, WithChunkReading, SkipsOnError, WithCustomValueBinder, WithCustomCsvSettings
{
    public $results = [];

    /** Row keys as produced by WithHeadingRow (slug formatter). */
    private string $codeKey;
    private string $designationKey;
    private string $qteKey;
    private string $delimiter;
    private string $inputEncoding;
    /** Row key of the barcode column; null when no barcode column was chosen. */
    private ?string $barcodeKey;

    /** Longest designation the products.prd_nom column accepts (characters). */
    public const MAX_NAME_LENGTH = 255;

    /** Column letter of the code header, found while binding the heading row. */
    private ?string $codeColumnLetter = null;

    /** Column letter of the barcode header (kept as text: leading zeros, 13+ digits). */
    private ?string $barcodeColumnLetter = null;

    /** True once the heading row was read. */
    private bool $headingSeen = false;

    /** Longest barcode products.prd_barcode accepts. */
    public const MAX_BARCODE_LENGTH = 191;

    public function __construct(
        ?string $codeColumn = null,
        ?string $designationColumn = null,
        ?string $qteColumn = null,
        string $delimiter = ',',
        string $inputEncoding = 'UTF-8',
        ?string $barcodeColumn = null
    ) {
        $this->codeKey = $this->toKey($codeColumn, 'code');
        $this->designationKey = $this->toKey($designationColumn, 'designation');
        $this->qteKey = $this->toKey($qteColumn, 'qte');
        $this->delimiter = $delimiter;
        $this->inputEncoding = $inputEncoding;
        $barcodeKey = $this->toKey($barcodeColumn, '');
        $this->barcodeKey = trim((string) $barcodeColumn) === '' || $barcodeKey === '' ? null : $barcodeKey;
    }

    /** A barcode column was asked for but the file has no such header. */
    public function missingBarcodeColumn(): bool
    {
        return $this->barcodeKey !== null && $this->headingSeen && $this->barcodeColumnLetter === null;
    }

    /**
     * Character encoding of an uploaded CSV, decided from its bytes:
     *  - "UTF-8" when the whole file is valid UTF-8 (with or without BOM);
     *  - "Windows-1252" when it is not, but every byte is defined in
     *    Windows-1252: this is what Excel writes for "CSV (séparateur:
     *    point-virgule)" on a French Windows, where "é" is the single byte
     *    0xE9. Reading such a file as UTF-8 is what produced corrupted
     *    designations ("D?signation", "DÃ©signation");
     *  - null when it is neither: the import is refused rather than guessed.
     * The bytes are never altered here: PhpSpreadsheet converts the file
     * from the declared encoding, losslessly.
     */
    public static function detectEncoding(string $filePath): ?string
    {
        $contents = @file_get_contents($filePath);
        if ($contents === false) {
            return null;
        }
        if (mb_check_encoding($contents, 'UTF-8')) {
            return 'UTF-8';
        }
        // Bytes left undefined by Windows-1252.
        if (strpbrk($contents, "\x81\x8D\x8F\x90\x9D") !== false) {
            return null;
        }
        // UTF-16/32 exports contain NUL bytes: not handled as Windows-1252.
        if (str_contains($contents, "\0")) {
            return null;
        }
        return 'Windows-1252';
    }

    /**
     * Detect the CSV delimiter from the first non-empty line (header row)
     * so both comma-separated and semicolon-separated Excel exports work.
     */
    public static function detectDelimiter(string $filePath): string
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return ',';
        }

        $firstLine = '';
        while (($line = fgets($handle)) !== false) {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $firstLine = $trimmed;
                break;
            }
        }
        fclose($handle);

        if ($firstLine === '') {
            return ',';
        }

        // Strip UTF-8 BOM if present.
        $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine);

        $bestDelimiter = ',';
        $bestCount = 1;

        foreach ([',', ';', "\t", '|'] as $candidate) {
            $columns = str_getcsv($firstLine, $candidate);
            $count = count($columns);
            if ($count > $bestCount) {
                $bestCount = $count;
                $bestDelimiter = $candidate;
            }
        }

        return $bestDelimiter;
    }

    public function getCsvSettings(): array
    {
        // input_encoding is a static setting in Laravel Excel: always set it
        // so a previous import's encoding never leaks into this one.
        return [
            'delimiter' => $this->delimiter,
            'input_encoding' => $this->inputEncoding,
        ];
    }

    /**
     * Lowercase the configured header name and format it the same way
     * WithHeadingRow formats the file's headings (Str::slug with "_"), so
     * "Désignation" or "Code Article" match the row keys.
     */
    private function toKey(?string $name, string $default): string
    {
        $name = mb_strtolower(trim((string) $name));
        if ($name === '') {
            $name = $default;
        }
        $key = Str::slug($name, '_');
        return $key === '' ? $default : $key;
    }
    // public $rawRows = [];   // NEW: store all raw rows Laravel reads

    public function bindValue(Cell $cell, $value)
    {
        // Heading row: remember which column holds the code header, wherever it is.
        if ($cell->getRow() === 1) {
            $this->headingSeen = true;
            $key = $this->toKey((string) $value, '');
            if ($key === $this->codeKey) {
                $this->codeColumnLetter = $cell->getColumn();
            }
            if ($this->barcodeKey !== null && $key === $this->barcodeKey) {
                $this->barcodeColumnLetter = $cell->getColumn();
            }
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
            return true;
        }

        // Data rows: always bind the code column as a string so leading zeros survive.
        if (($this->codeColumnLetter !== null && $cell->getColumn() === $this->codeColumnLetter)
            || ($this->barcodeColumnLetter !== null && $cell->getColumn() === $this->barcodeColumnLetter)) {
            $cell->setValueExplicit($value === null ? '' : (string) $value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function model(array $row)
    {
        // Save raw row exactly as Laravel read it (very important for debugging leading zeros)
        // $this->rawRows[] = $row;
        $productCode = $row[$this->codeKey] ?? null;
        $productCode = $productCode === null ? null : trim((string) $productCode);
        $productName = $row[$this->designationKey] ?? null;
        $productQte = $this->normalizeQte($row[$this->qteKey] ?? null);
        // Barcode: only when a barcode column was chosen. An empty cell keeps
        // the product's current barcode (never erased by an import).
        $barcode = null;
        if ($this->barcodeKey !== null) {
            $barcode = trim((string) ($row[$this->barcodeKey] ?? ''));
            $barcode = $barcode === '' ? null : $barcode;
        }

        try {
            if (empty($productCode) || empty($productName)) {
                $this->results[] = [
                    'prd_no' => (string) $productCode,
                    'prd_nom' => (string) $productName,
                    'prd_qte' => $productQte,
                    'reason' => 'Missing Code or Designation',
                    'status' => 'failed'
                ];
                return null;
            }

            $productName = (string) $productName;
            if (!mb_check_encoding($productName, 'UTF-8') || !mb_check_encoding($productCode, 'UTF-8')) {
                $this->results[] = [
                    'prd_no' => mb_convert_encoding($productCode, 'UTF-8', 'UTF-8'),
                    'prd_nom' => mb_convert_encoding($productName, 'UTF-8', 'UTF-8'),
                    'prd_qte' => $productQte,
                    'reason' => 'Invalid characters (not UTF-8): row not imported',
                    'status' => 'failed'
                ];
                return null;
            }
            if ($barcode !== null && (!mb_check_encoding($barcode, 'UTF-8') || mb_strlen($barcode) > self::MAX_BARCODE_LENGTH)) {
                $this->results[] = $this->result($productCode, $productName, $productQte, $barcode,
                    'Invalid barcode (not UTF-8 or longer than ' . self::MAX_BARCODE_LENGTH . ' characters): row not imported', 'failed');
                return null;
            }
            if ($barcode !== null) {
                $owner = Product::where('prd_barcode', $barcode)->where('prd_no', '!=', $productCode)->value('prd_no');
                if ($owner !== null) {
                    $this->results[] = $this->result($productCode, $productName, $productQte, $barcode,
                        "Barcode {$barcode} already used by product {$owner}: row not imported", 'failed');
                    return null;
                }
            }
            if (mb_strlen($productName) > self::MAX_NAME_LENGTH || mb_strlen($productCode) > 255) {
                $this->results[] = [
                    'prd_no' => $productCode,
                    'prd_nom' => $productName,
                    'prd_qte' => $productQte,
                    'reason' => 'Designation longer than ' . self::MAX_NAME_LENGTH . ' characters (' . mb_strlen($productName) . '): row not imported, nothing truncated',
                    'status' => 'failed'
                ];
                return null;
            }

            $existing = Product::where('prd_no', $productCode)->first();

            if ($existing) {

                $sameName = trim((string) $existing->prd_nom) === trim((string) $productName);
                $existingQte = $existing->prd_qte === null ? null : round((float) $existing->prd_qte, 2);
                $sameQte = $existingQte === $productQte;
                $sameBarcode = $barcode === null || (string) $existing->prd_barcode === $barcode;

                // SAME NAME, QTE AND BARCODE → SKIP
                if ($sameName && $sameQte && $sameBarcode) {
                    $this->results[] = $this->result($productCode, $productName, $productQte, $barcode ?? $existing->prd_barcode,
                        'Already exists (same name and qte' . ($barcode !== null ? ' and barcode' : '') . ')', 'skipped');
                    return null;
                }

                // NAME, QTE OR BARCODE CHANGED → UPDATE
                $existing->prd_nom = $productName;
                $existing->prd_qte = $productQte;
                if ($barcode !== null) {
                    $existing->prd_barcode = $barcode;
                }
                $existing->save();

                $changed = [];
                if (!$sameName) $changed[] = 'name';
                if (!$sameQte) $changed[] = 'qte';
                if (!$sameBarcode) $changed[] = 'barcode';

                $this->results[] = $this->result($productCode, $productName, $productQte, $existing->prd_barcode,
                    'Updated (' . implode(' and ', $changed) . ' changed)', 'updated');
                return null;
            }

            // CREATE NEW. Saved here, inside the try, so a database error is
            // reported for this row instead of being swallowed by onError()
            // after the row was already listed as created.
            $attributes = [
                'prd_no' => (string) $productCode,
                'prd_nom' => (string) $productName,
                'prd_qte' => $productQte,
            ];
            if ($barcode !== null) {
                $attributes['prd_barcode'] = $barcode;
            }
            $product = new Product($attributes);
            $product->save();

            $this->results[] = $this->result($productCode, $productName, $productQte, $barcode, 'Created successfully', 'success');

            return null;

        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('products import row failed', ['prd_no' => (string) $productCode, 'exception' => $e]);
            $this->results[] = [
                'prd_no' => (string) $productCode,
                'prd_nom' => (string) $productName,
                'prd_qte' => $productQte,
                // The exception text can hold SQL and other rows' data: the
                // client gets its type, the log gets the details.
                'reason' => 'Not saved: ' . class_basename($e)
                    . ($e instanceof \Illuminate\Database\QueryException ? ' (SQLSTATE ' . $e->getCode() . ')' : ''),
                'status' => 'failed'
            ];
            return null;
        }
    }



    /** One line of the import report; prd_barcode only when it has one. */
    private function result($code, $name, $qte, ?string $barcode, string $reason, string $status): array
    {
        $line = [
            'prd_no' => (string) $code,
            'prd_nom' => (string) $name,
            'prd_qte' => $qte,
            'reason' => $reason,
            'status' => $status,
        ];
        if ($barcode !== null && $barcode !== '') {
            $line['prd_barcode'] = $barcode;
        }
        return $line;
    }

    /**
     * Turn the CSV "qte" cell into a float rounded to 2 decimals, or null
     * when it is empty or not a number. Accepts "12", "12.5", "12,5", " 3 ".
     */
    private function normalizeQte($value): ?float
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return round((float) $value, 2);
        }

        $value = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim((string) $value));
        if ($value === '' || !is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    public function onError(Throwable $e)
    {
        // Rows report their own failures in model(); anything reaching here
        // is listed too, so no row disappears silently.
        $this->results[] = [
            'prd_no' => null,
            'prd_nom' => null,
            'prd_qte' => null,
            'reason' => 'Row not imported: ' . class_basename($e),
            'status' => 'failed'
        ];
    }

    // Read 1000 rows at a time
    public function chunkSize(): int
    {
        return 1000;
    }

    // Insert 100 records at once
    public function batchSize(): int
    {
        return 100;
    }
}
