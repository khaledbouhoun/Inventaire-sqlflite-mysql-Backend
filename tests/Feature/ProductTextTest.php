<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Production error "SQLSTATE[22001] Data too long for column 'prd_qr'":
 * the mobile app stores "<prd_no> / <designation>" in prd_qr, so long French
 * designations must be stored whole, in UTF-8, through create, update and
 * import. Nothing may be truncated or silently re-encoded.
 */
class ProductTextTest extends ApiTestCase
{
    private const FRENCH = 'Câble électrique à gaine noire, façon cœur œuvré — dénudé, è';

    private function longDesignation(int $chars = 600): string
    {
        $text = '';
        while (mb_strlen($text) < $chars) {
            $text .= self::FRENCH . ' ';
        }
        return rtrim(mb_substr($text, 0, $chars - 1)) . 'é';
    }

    public function test_create_keeps_french_characters_and_long_qr_exactly(): void
    {
        $qr = 'P10 / ' . $this->longDesignation(600);
        $this->assertGreaterThan(255, mb_strlen($qr));

        $this->asAdmin('POST', '/api/products', [
            'prd_no' => 'P10',
            'prd_nom' => mb_substr(self::FRENCH, 0, 255),
            'prd_qr' => $qr,
        ])->assertCreated();

        $row = DB::table('products')->where('prd_no', 'P10')->first();
        $this->assertSame($qr, $row->prd_qr);
        $this->assertSame(self::FRENCH, $row->prd_nom);
        $this->assertSame($qr, $this->asAdmin('GET', '/api/products/P10')->json('prd_qr'));
    }

    public function test_employee_update_of_qr_with_long_french_text_is_stored_whole(): void
    {
        $qr = 'P1 / ' . $this->longDesignation(1000);

        $this->api('POST', '/api/products/P1', ['prd_qr' => $qr])->assertOk()->assertJsonPath('prd_qr', $qr);

        $stored = DB::table('products')->where('prd_no', 'P1')->value('prd_qr');
        $this->assertSame($qr, $stored);
        foreach (['é', 'è', 'à', 'ç', 'œ'] as $c) {
            $this->assertStringContainsString($c, $stored);
        }
    }

    public function test_quantity_only_update_does_not_erase_the_qr(): void
    {
        DB::table('products')->where('prd_no', 'P1')->update(['prd_qr' => 'P1 / Équerre']);

        $this->asAdmin('POST', '/api/products/P1', ['prd_qte' => 4])->assertOk();

        $this->assertSame('P1 / Équerre', DB::table('products')->where('prd_no', 'P1')->value('prd_qr'));
    }

    public function test_qr_over_the_text_limit_is_refused_not_truncated(): void
    {
        DB::table('products')->where('prd_no', 'P1')->update(['prd_qr' => 'avant']);
        $tooLong = str_repeat('é', 40000); // 80,000 bytes > 65,535

        $this->api('POST', '/api/products/P1', ['prd_qr' => $tooLong])
            ->assertStatus(422)->assertJsonValidationErrors('prd_qr');

        $this->assertSame('avant', DB::table('products')->where('prd_no', 'P1')->value('prd_qr'));
    }

    public function test_invalid_utf8_is_refused_with_422(): void
    {
        $latin1 = "P1 / Caf\xE9"; // Windows-1252 bytes sent as form data

        $this->withHeaders([
            'X-API-KEY' => self::KEY,
            'Authorization' => 'Bearer ' . $this->tokenFor(self::EMPLOYEE),
            'Accept' => 'application/json',
        ])->post('/api/products/P1', ['prd_qr' => $latin1])
            ->assertStatus(422)->assertJsonValidationErrors('prd_qr');

        $this->assertNull(DB::table('products')->where('prd_no', 'P1')->value('prd_qr'));
    }

    public function test_designation_over_255_characters_is_refused_on_create(): void
    {
        $this->asAdmin('POST', '/api/products', [
            'prd_no' => 'P11',
            'prd_nom' => $this->longDesignation(256),
        ])->assertStatus(422)->assertJsonValidationErrors('prd_nom');

        $this->assertNull(Product::find('P11'));
    }

    private function upload(string $bytes, string $name = 'produits.csv'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_');
        file_put_contents($path, $bytes);
        return new UploadedFile($path, $name, 'text/csv', null, true);
    }

    public function test_import_of_utf8_csv_keeps_accents(): void
    {
        $csv = "\xEF\xBB\xBFcode;designation;qte\nA1;Équerre à béton façon cœur;3\nA2;Pièce détachée;4,5\n";

        $this->asAdmin('POST', '/api/products/import', ['file' => $this->upload($csv)])->assertCreated();

        $this->assertSame('Équerre à béton façon cœur', Product::find('A1')->prd_nom);
        $this->assertSame('Pièce détachée', Product::find('A2')->prd_nom);
    }

    public function test_import_of_excel_windows_1252_csv_is_converted_not_corrupted(): void
    {
        // What Excel "CSV (séparateur: point-virgule)" writes on French Windows.
        $utf8 = "code;désignation;qte\nB1;Équerre à béton façon cœur;3\nB2;Pièce détachée ç;2\n";
        $cp1252 = mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8');
        $this->assertFalse(mb_check_encoding($cp1252, 'UTF-8'));

        $this->asAdmin('POST', '/api/products/import', [
            'file' => $this->upload($cp1252),
            'designation_column' => 'désignation',
        ])->assertCreated();

        $this->assertSame('Équerre à béton façon cœur', Product::find('B1')->prd_nom);
        $this->assertSame('Pièce détachée ç', Product::find('B2')->prd_nom);
    }

    public function test_import_reports_too_long_designation_instead_of_truncating_it(): void
    {
        $long = $this->longDesignation(300);
        $csv = "code;designation;qte\nC1;{$long};1\nC2;Court;2\n";

        $res = $this->asAdmin('POST', '/api/products/import', ['file' => $this->upload($csv)])->assertCreated();

        $this->assertNull(Product::find('C1'));
        $this->assertSame('Court', Product::find('C2')->prd_nom);
        $c1 = collect($res->json('data'))->firstWhere('prd_no', 'C1');
        $this->assertSame('failed', $c1['status']);
        $this->assertStringContainsString('255', $c1['reason']);
    }

    public function test_import_of_undecodable_file_is_refused(): void
    {
        $csv = "code;designation\nD1;bad \x81\x9D bytes\n";

        $this->asAdmin('POST', '/api/products/import', ['file' => $this->upload($csv)])
            ->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertNull(Product::find('D1'));
    }
}
