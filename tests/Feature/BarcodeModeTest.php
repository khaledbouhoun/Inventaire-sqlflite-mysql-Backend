<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Support\ClientMode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Barcode client mode: client_mode setting, products.prd_barcode, import of
 * the barcode column, and no QR generation by employees in barcode mode.
 */
class BarcodeModeTest extends ApiTestCase
{
    private function upload(string $bytes): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_');
        file_put_contents($path, $bytes);
        return new UploadedFile($path, 'produits.csv', 'text/csv', null, true);
    }

    public function test_default_mode_is_qr(): void
    {
        $this->api('GET', '/api/settings')
            ->assertOk()
            ->assertExactJson(['client_mode' => 'qr', 'qr_generation' => true]);
    }

    public function test_admin_switches_to_barcode_and_employees_read_it(): void
    {
        $this->asAdmin('POST', '/api/settings', ['client_mode' => 'barcode'])
            ->assertOk()->assertJsonPath('client_mode', 'barcode')->assertJsonPath('qr_generation', false);

        $this->api('GET', '/api/settings')->assertOk()->assertJsonPath('qr_generation', false);

        $this->asAdmin('POST', '/api/settings', ['client_mode' => 'qr'])->assertOk()->assertJsonPath('qr_generation', true);
    }

    public function test_only_admins_change_the_mode_and_values_are_checked(): void
    {
        $this->api('POST', '/api/settings', ['client_mode' => 'barcode'])->assertStatus(403);
        $this->asAdmin('POST', '/api/settings', ['client_mode' => 'other'])->assertStatus(422);
        $this->assertSame('qr', ClientMode::current());
        $this->api('GET', '/api/settings', [], self::KEY, null)->assertStatus(401);
    }

    public function test_barcode_mode_refuses_qr_generation_by_employees(): void
    {
        ClientMode::set(ClientMode::BARCODE);

        $this->api('POST', '/api/gestqr/generate', ['gqr_lemp_no' => 1, 'gqr_prd_no' => 'P1', 'prd_qr' => 'P1 / Produit 1'])
            ->assertStatus(422)->assertJsonPath('code', 'qr_generation_disabled');
        $this->api('POST', '/api/gestqr', ['gqr_lemp_no' => 1, 'gqr_prd_no' => 'P1'])
            ->assertStatus(422)->assertJsonPath('code', 'qr_generation_disabled');
        $this->api('POST', '/api/products/P1', ['prd_qr' => 'P1 / Produit 1'])
            ->assertStatus(422)->assertJsonPath('code', 'qr_generation_disabled');

        $this->assertSame(0, DB::table('gestqr')->count());
        $this->assertNull(Product::find('P1')->prd_qr);
    }

    public function test_qr_mode_keeps_qr_generation(): void
    {
        $this->api('POST', '/api/gestqr/generate', ['gqr_lemp_no' => 1, 'gqr_prd_no' => 'P1', 'prd_qr' => 'P1 / Produit 1'])
            ->assertStatus(201);
    }

    public function test_products_list_carries_the_barcode(): void
    {
        DB::table('products')->where('prd_no', 'P1')->update(['prd_barcode' => '0612345678901']);

        $list = collect($this->api('GET', '/api/products')->assertOk()->json());
        $this->assertSame('0612345678901', $list->firstWhere('prd_no', 'P1')['prd_barcode']);
        $this->assertNull($list->firstWhere('prd_no', 'P2')['prd_barcode']);

        $this->api('GET', '/api/products/search/0612345678901')->assertOk()->assertJsonPath('count', 1);
    }

    public function test_admin_sets_a_barcode_and_duplicates_are_refused(): void
    {
        $this->asAdmin('POST', '/api/products/P1', ['prd_barcode' => '123'])->assertOk();
        $this->assertSame('123', Product::find('P1')->prd_barcode);

        $this->asAdmin('POST', '/api/products/P2', ['prd_barcode' => '123'])
            ->assertStatus(409)->assertJsonPath('code', 'barcode_taken');
        $this->asAdmin('POST', '/api/products', ['prd_no' => 'P3', 'prd_nom' => 'Trois', 'prd_barcode' => '123'])
            ->assertStatus(409);

        // Employees cannot change it.
        $this->api('POST', '/api/products/P2', ['prd_barcode' => '999'])->assertStatus(403);
    }

    public function test_import_reads_the_chosen_barcode_column_as_text(): void
    {
        $csv = "code;designation;qte;EAN 13\nA1;Article un;3;0612345678901\nA2;Article deux;4;\nP1;Produit 1;;3000000000017\n";

        $res = $this->asAdmin('POST', '/api/products/import', [
            'file' => $this->upload($csv),
            'barcode_column' => 'ean 13',
        ])->assertCreated();

        // Leading zero kept, 13 digits not turned into a float.
        $this->assertSame('0612345678901', Product::find('A1')->prd_barcode);
        $this->assertNull(Product::find('A2')->prd_barcode);
        $this->assertSame('3000000000017', Product::find('P1')->prd_barcode);
        $this->assertNull($res->json('warnings'));
        $p1 = collect($res->json('data'))->firstWhere('prd_no', 'P1');
        $this->assertSame('updated', $p1['status']);
        $this->assertStringContainsString('barcode', $p1['reason']);
    }

    public function test_import_without_barcode_column_keeps_existing_barcodes(): void
    {
        DB::table('products')->where('prd_no', 'P1')->update(['prd_barcode' => '555']);
        $csv = "code;designation;qte\nP1;Produit 1;2\n";

        $this->asAdmin('POST', '/api/products/import', ['file' => $this->upload($csv)])->assertCreated();

        $this->assertSame('555', Product::find('P1')->prd_barcode);
    }

    public function test_import_refuses_a_barcode_used_by_another_product(): void
    {
        DB::table('products')->where('prd_no', 'P2')->update(['prd_barcode' => '777']);
        $csv = "code;designation;barcode\nB1;Nouveau;777\n";

        $res = $this->asAdmin('POST', '/api/products/import', [
            'file' => $this->upload($csv),
            'barcode_column' => 'barcode',
        ])->assertCreated();

        $this->assertNull(Product::find('B1'));
        $this->assertSame('failed', $res->json('data.0.status'));
        $this->assertStringContainsString('P2', $res->json('data.0.reason'));
    }

    public function test_import_warns_when_the_barcode_column_is_missing(): void
    {
        $csv = "code;designation\nC1;Article\n";

        $res = $this->asAdmin('POST', '/api/products/import', [
            'file' => $this->upload($csv),
            'barcode_column' => 'gencod',
        ])->assertCreated();

        $this->assertNotNull(Product::find('C1'));
        $this->assertStringContainsString('gencod', $res->json('warnings.0'));
    }
}
