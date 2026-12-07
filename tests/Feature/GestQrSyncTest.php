<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class GestQrSyncTest extends ApiTestCase
{
    private function qr(array $overrides = []): array
    {
        return array_merge([
            'gqr_lemp_no' => 1,
            'gqr_usr_no' => 7,
            'gqr_prd_no' => 'P1',
            'gqr_no' => 99, // client-side number: ignored, the server numbers records
            'gqr_date' => '2026-12-01T10:00:00',
        ], $overrides);
    }

    public function test_store_assigns_server_number(): void
    {
        $this->api('POST', '/api/gestqr', $this->qr())
            ->assertStatus(201)
            ->assertJsonPath('data.gqr_no', 1)
            ->assertJsonPath('data.gqr_prd_no', 'P1');
    }

    public function test_duplicate_returns_409_with_the_existing_record(): void
    {
        $this->api('POST', '/api/gestqr', $this->qr())->assertStatus(201);
        $this->api('POST', '/api/gestqr', $this->qr())
            ->assertStatus(409)
            ->assertJsonPath('code', 'duplicate')
            ->assertJsonPath('data.gqr_prd_no', 'P1')
            ->assertJsonPath('data.gqr_usr_no', 7)
            ->assertJsonPath('data.gqr_lemp_no', 1)
            ->assertJsonPath('data.gqr_no', 1);
        $this->assertSame(1, DB::table('gestqr')->count());
    }

    public function test_unknown_product_returns_422(): void
    {
        $this->api('POST', '/api/gestqr', $this->qr(['gqr_prd_no' => 'GONE']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['gqr_prd_no']);
    }

    public function test_empty_collection_keeps_404_contract(): void
    {
        // Existing clients rely on this; the mobile app treats it as "empty list".
        $this->api('GET', '/api/gestqr/1/7')->assertStatus(404)->assertJsonPath('message', 'Record not found');
    }

    public function test_filtered_index_finds_a_record_by_identity(): void
    {
        $this->api('POST', '/api/gestqr', $this->qr())->assertStatus(201);
        $this->api('GET', '/api/gestqr?lemp_no=1&usr_no=7&prd_no=P1')
            ->assertStatus(200)
            ->assertJsonPath('0.gqr_prd_no', 'P1');
    }

    public function test_product_qr_update_and_missing_product(): void
    {
        $this->api('POST', '/api/products/P1', ['prd_qr' => 'P1 / Produit 1'])->assertStatus(200);
        $this->assertSame('P1 / Produit 1', DB::table('products')->where('prd_no', 'P1')->value('prd_qr'));
        $this->api('POST', '/api/products/GONE', ['prd_qr' => 'x'])->assertStatus(404);
    }
}
