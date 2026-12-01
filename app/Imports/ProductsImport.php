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

    /** Column letter of the code header, found while binding the heading row. */
    private ?string $codeColumnLetter = null;

    public function __construct(
        ?string $codeColumn = null,
        ?string $designationColumn = null,
        ?string $qteColumn = null,
        string $delimiter = ','
    ) {
        $this->codeKey = $this->toKey($codeColumn, 'code');
        $this->designationKey = $this->toKey($designationColumn, 'designation');
        $this->qteKey = $this->toKey($qteColumn, 'qte');
        $this->delimiter = $delimiter;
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
        return [
            'delimiter' => $this->delimiter,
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
            if ($this->toKey((string) $value, '') === $this->codeKey) {
                $this->codeColumnLetter = $cell->getColumn();
            }
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
            return true;
        }

        // Data rows: always bind the code column as a string so leading zeros survive.
        if ($this->codeColumnLetter !== null && $cell->getColumn() === $this->codeColumnLetter) {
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

            $existing = Product::where('prd_no', $productCode)->first();

            if ($existing) {

                $sameName = trim((string) $existing->prd_nom) === trim((string) $productName);
                $existingQte = $existing->prd_qte === null ? null : round((float) $existing->prd_qte, 2);
                $sameQte = $existingQte === $productQte;

                // SAME NAME AND SAME QTE → SKIP
                if ($sameName && $sameQte) {

                    $this->results[] = [
                        'prd_no' => (string) $productCode,
                        'prd_nom' => (string) $productName,
                        'prd_qte' => $productQte,
                        'reason' => 'Already exists (same name and qte)',
                        'status' => 'skipped'
                    ];
                    return null;
                }

                // NAME OR QTE CHANGED → UPDATE
                $existing->prd_nom = $productName;
                $existing->prd_qte = $productQte;
                $existing->save();

                $changed = [];
                if (!$sameName) $changed[] = 'name';
                if (!$sameQte) $changed[] = 'qte';

                $this->results[] = [
                    'prd_no' => (string) $productCode,
                    'prd_nom' => (string) $productName,
                    'prd_qte' => $productQte,
                    'reason' => 'Updated (' . implode(' and ', $changed) . ' changed)',
                    'status' => 'updated'
                ];
                return null;
            }

            // CREATE NEW
            $product = new Product([
                'prd_no' => (string) $productCode,
                'prd_nom' => (string) $productName,
                'prd_qte' => $productQte,
            ]);

            $this->results[] = [
                'prd_no' => (string) $productCode,
                'prd_nom' => (string) $productName,
                'prd_qte' => $productQte,
                'reason' => 'Created successfully',
                'status' => 'success'
            ];

            return $product;

        } catch (Throwable $e) {
            $this->results[] = [
                'prd_no' => (string) $productCode,
                'prd_nom' => (string) $productName,
                'prd_qte' => $productQte,
                'reason' => $e->getMessage(),
                'status' => 'failed'
            ];
            return null;
        }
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
        // Optional: log global errors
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
