<?php

namespace App\Imports;

use App\Models\Product;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Maatwebsite\Excel\Concerns\SkipsOnError;
use Throwable;

class ProductsImport extends DefaultValueBinder implements ToModel, WithHeadingRow, WithChunkReading, SkipsOnError
{
    public $results = [];
    // public $rawRows = [];   // NEW: store all raw rows Laravel reads

    public function bindValue(Cell $cell, $value)
    {
        // Force "code" column to string
        if ($cell->getColumn() === 'A') { // Adjust A to your code column
            $cell->setValueExplicit($value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function model(array $row)
    {
        // Save raw row exactly as Laravel read it (very important for debugging leading zeros)
        // $this->rawRows[] = $row;
        $productCode = $row['code'] ?? null;
        $productName = $row['designation'] ?? null;
        $productQte = $this->normalizeQte($row['qte'] ?? null);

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
