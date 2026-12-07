<?php

namespace Tests\Unit;

use App\Imports\ProductsImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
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

        $this->assertSame(['delimiter' => ';', 'input_encoding' => 'UTF-8'], $import->getCsvSettings());
        $this->assertSame('Windows-1252', (new ProductsImport(null, null, null, ';', 'Windows-1252'))->getCsvSettings()['input_encoding']);
    }

    public function test_semicolon_csv_with_text_plain_mime_passes_validation(): void
    {
        $path = $this->createTempCsv("id;Nom;qte\n1;a;10\n2;b;20\n");
        $uploaded = new UploadedFile($path, 'Classeur1.csv', 'text/csv', null, true);

        $validator = Validator::make(
            ['file' => $uploaded],
            ['file' => 'required|file|mimes:csv,txt']
        );

        $this->assertFalse($validator->fails());
        @unlink($path);
    }

    public function test_detects_encoding(): void
    {
        $utf8 = $this->createTempCsv("code;designation\n1;Équerre œ\n");
        $bom = $this->createTempCsv("\xEF\xBB\xBFcode;designation\n1;Équerre\n");
        $cp1252 = $this->createTempCsv("code;designation\n1;\xC9querre \x9C\n");
        $binary = $this->createTempCsv("code;designation\n1;\x81\x8D\n");
        $utf16 = $this->createTempCsv("\xFF\xFEc\0o\0d\0e\0");

        $this->assertSame('UTF-8', ProductsImport::detectEncoding($utf8));
        $this->assertSame('UTF-8', ProductsImport::detectEncoding($bom));
        $this->assertSame('Windows-1252', ProductsImport::detectEncoding($cp1252));
        $this->assertNull(ProductsImport::detectEncoding($binary));
        $this->assertNull(ProductsImport::detectEncoding($utf16));

        foreach ([$utf8, $bom, $cp1252, $binary, $utf16] as $p) {
            @unlink($p);
        }
    }

    private function createTempCsv(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_test_');
        file_put_contents($path, $contents);

        return $path;
    }
}
