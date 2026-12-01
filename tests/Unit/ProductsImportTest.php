<?php

namespace Tests\Unit;

use App\Imports\ProductsImport;
use Tests\TestCase;

class ProductsImportTest extends TestCase
{
    public function test_detects_comma_delimiter(): void
    {
        $path = $this->createTempCsv("code,designation,qte\n001,Item A,10\n");

        $this->assertSame(',', ProductsImport::detectDelimiter($path));
        @unlink($path);
    }

    public function test_detects_semicolon_delimiter_even_with_bom_and_commas_in_rows(): void
    {
        $path = $this->createTempCsv("\xEF\xBB\xBFcode;designation;qte\n001;\"Vis, 5mm\";12,5\n");

        $this->assertSame(';', ProductsImport::detectDelimiter($path));
        @unlink($path);
    }

    public function test_detects_tab_and_pipe_delimiters(): void
    {
        $tabPath = $this->createTempCsv("code\tdesignation\tqte\n001\tItem A\t5\n");
        $pipePath = $this->createTempCsv("code|designation|qte\n001|Item A|5\n");

        $this->assertSame("\t", ProductsImport::detectDelimiter($tabPath));
        $this->assertSame('|', ProductsImport::detectDelimiter($pipePath));

        @unlink($tabPath);
        @unlink($pipePath);
    }

    public function test_get_csv_settings_uses_configured_delimiter(): void
    {
        $import = new ProductsImport(null, null, null, ';');

        $this->assertSame(['delimiter' => ';'], $import->getCsvSettings());
    }

    private function createTempCsv(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_test_');
        file_put_contents($path, $contents);

        return $path;
    }
}
