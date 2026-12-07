<?php

namespace Tests\Feature;

use App\Models\GestQr;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/gestqr/generate: one QR generation (product prd_qr + gestqr
 * record) in a single request and a single transaction.
 */
class QrGenerateTest extends ApiTestCase
{
    private function body(array $overrides = []): array
    {
        return array_merge([
            'gqr_lemp_no' => 1,
            'gqr_prd_no' => 'P1',
            'prd_qr' => 'P1 / Produit 1',
            'gqr_date' => '2026-12-07T10:00:00',
        ], $overrides);
    }

    private function qrOf(string $prd): ?string
    {
        return DB::table('products')->where('prd_no', $prd)->value('prd_qr');
    }

    public function test_one_request_creates_the_record_and_stores_the_qr_value(): void
    {
        $this->api('POST', '/api/gestqr/generate', $this->body())
            ->assertStatus(201)
            ->assertJsonPath('code', 'created')
            ->assertJsonPath('data.gqr_no', 1)
            ->assertJsonPath('data.gqr_usr_no', self::EMPLOYEE)
            ->assertJsonPath('data.gqr_prd_no', 'P1')
            ->assertJsonPath('product.prd_no', 'P1')
            ->assertJsonPath('product.prd_qr', 'P1 / Produit 1');

        $this->assertSame('P1 / Produit 1', $this->qrOf('P1'));
        $this->assertSame(1, DB::table('gestqr')->count());
    }

    public function test_retry_is_idempotent_and_answers_409_with_the_existing_record(): void
    {
        $this->api('POST', '/api/gestqr/generate', $this->body())->assertStatus(201);
        $this->api('POST', '/api/gestqr/generate', $this->body())
            ->assertStatus(409)
            ->assertJsonPath('code', 'duplicate')
            ->assertJsonPath('data.gqr_no', 1)
            ->assertJsonPath('data.gqr_prd_no', 'P1')
            ->assertJsonPath('data.gqr_usr_no', self::EMPLOYEE)
            ->assertJsonPath('data.gqr_lemp_no', 1)
            ->assertJsonPath('product.prd_qr', 'P1 / Produit 1');

        $this->assertSame(1, DB::table('gestqr')->count());
        $this->assertSame('P1 / Produit 1', $this->qrOf('P1'));
    }

    public function test_completes_a_half_finished_two_step_generation(): void
    {
        // Old app: POST /api/gestqr succeeded, POST /api/products/P1 did not.
        $this->api('POST', '/api/gestqr', ['gqr_lemp_no' => 1, 'gqr_prd_no' => 'P1'])->assertStatus(201);
        $this->assertNull($this->qrOf('P1'));

        $this->api('POST', '/api/gestqr/generate', $this->body())
            ->assertStatus(409)
            ->assertJsonPath('data.gqr_no', 1);
        $this->assertSame('P1 / Produit 1', $this->qrOf('P1'));
        $this->assertSame(1, DB::table('gestqr')->count());
    }

    public function test_numbers_follow_the_employee_sequence(): void
    {
        $this->api('POST', '/api/gestqr/generate', $this->body())->assertStatus(201);
        $this->api('POST', '/api/gestqr/generate', $this->body(['gqr_prd_no' => 'P2', 'prd_qr' => 'P2 / Produit 2']))
            ->assertStatus(201)
            ->assertJsonPath('data.gqr_no', 2);
    }

    public function test_nothing_is_written_when_the_record_cannot_be_created(): void
    {
        GestQr::creating(function () {
            throw new \RuntimeException('simulated failure after the product update');
        });

        $this->api('POST', '/api/gestqr/generate', $this->body())
            ->assertStatus(500)
            ->assertJsonPath('code', 'server_error');

        $this->assertNull($this->qrOf('P1'), 'the product update is rolled back with the record');
        $this->assertSame(0, DB::table('gestqr')->count());
    }

    public function test_another_employees_record_is_refused(): void
    {
        $this->api('POST', '/api/gestqr/generate', $this->body(['gqr_usr_no' => self::OTHER_EMPLOYEE]))
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden_employee');
        $this->assertNull($this->qrOf('P1'));
        $this->assertSame(0, DB::table('gestqr')->count());
    }

    public function test_token_is_required(): void
    {
        $this->legacyApi('POST', '/api/gestqr/generate', $this->body(['gqr_usr_no' => self::EMPLOYEE]))->assertStatus(401);
        $this->assertNull($this->qrOf('P1'));
    }

    public function test_api_key_is_required(): void
    {
        $this->api('POST', '/api/gestqr/generate', $this->body(), null)->assertStatus(401);
        $this->assertSame(0, DB::table('gestqr')->count());
    }

    public function test_legacy_client_during_the_transition_names_the_employee(): void
    {
        $this->allowLegacyClients();
        $this->legacyApi('POST', '/api/gestqr/generate', $this->body(['gqr_usr_no' => self::OTHER_EMPLOYEE]))
            ->assertStatus(201)
            ->assertJsonPath('data.gqr_usr_no', self::OTHER_EMPLOYEE);
    }

    public function test_validation_errors_write_nothing(): void
    {
        $this->api('POST', '/api/gestqr/generate', $this->body(['gqr_prd_no' => 'GONE']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['gqr_prd_no']);
        $this->api('POST', '/api/gestqr/generate', $this->body(['prd_qr' => null]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prd_qr']);
        $this->api('POST', '/api/gestqr/generate', $this->body(['gqr_lemp_no' => 99]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['gqr_lemp_no']);

        $this->assertNull($this->qrOf('P1'));
        $this->assertSame(0, DB::table('gestqr')->count());
    }

    public function test_old_two_step_endpoints_still_work_for_older_phones(): void
    {
        $this->api('POST', '/api/products/P1', ['prd_qr' => 'P1 / Produit 1'])->assertStatus(200);
        $this->api('POST', '/api/gestqr', ['gqr_lemp_no' => 1, 'gqr_prd_no' => 'P1'])->assertStatus(201);
        $this->api('POST', '/api/gestqr', ['gqr_lemp_no' => 1, 'gqr_prd_no' => 'P1'])->assertStatus(409);
        $this->assertSame('P1 / Produit 1', $this->qrOf('P1'));
    }
}
