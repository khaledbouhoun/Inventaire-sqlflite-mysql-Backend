<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * GET /api/gestqr/generated: "QR already generated" is per emplacement.
 */
class GeneratedByEmplacementTest extends ApiTestCase
{
    private function record(int $lemp, int $usr, string $prd, int $no = 1): void
    {
        DB::table('gestqr')->insert(['gqr_no' => $no, 'gqr_lemp_no' => $lemp, 'gqr_usr_no' => $usr, 'gqr_prd_no' => $prd, 'gqr_date' => now()]);
    }

    public function test_lists_products_generated_at_the_emplacement_by_any_employee(): void
    {
        $this->record(1, self::ADMIN, 'P1');          // another user, same emplacement
        $this->record(2, self::OTHER_EMPLOYEE, 'P2'); // other emplacement

        $this->api('GET', '/api/gestqr/generated?lemp_no=1')->assertOk()
            ->assertJsonPath('lemp_no', 1)->assertJsonPath('products', ['P1']);
    }

    public function test_an_employee_only_gets_their_own_emplacement(): void
    {
        $this->record(2, self::OTHER_EMPLOYEE, 'P2');
        // Employee 7 works at emplacement 1: emplacement 2 answers an empty list (not 403).
        $this->api('GET', '/api/gestqr/generated?lemp_no=2')->assertOk()->assertJsonPath('products', []);
        $this->asAdmin('GET', '/api/gestqr/generated?lemp_no=2')->assertOk()->assertJsonPath('products', ['P2']);
    }

    public function test_lemp_no_is_required(): void
    {
        $this->api('GET', '/api/gestqr/generated')->assertStatus(422);
    }
}
