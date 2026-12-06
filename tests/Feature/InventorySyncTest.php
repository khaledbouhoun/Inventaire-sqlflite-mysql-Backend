<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * Server side of the offline sync protocol for inventory lines
 * (scenarios 7, 13, 14 and 15 of the sync test plan).
 */
class InventorySyncTest extends ApiTestCase
{
    private function line(array $overrides = []): array
    {
        return array_merge([
            'inv_lemp_no' => 1,
            'inv_pntg_no' => 1,
            'inv_usr_no' => 7,
            'inv_prd_no' => 'P1',
            'inv_exp' => '10',
            'inv_qte' => 10,
            'inv_date' => '2026-12-01T10:00:00',
        ], $overrides);
    }

    private function serverLine(): object
    {
        $rows = DB::table('invontaie')->get();
        $this->assertCount(1, $rows, 'exactly one line per business identity');
        return $rows->first();
    }

    public function test_new_line_is_created_with_revision_1(): void
    {
        $res = $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 1]));

        $res->assertStatus(201)
            ->assertJsonPath('code', 'created')
            ->assertJsonPath('data.inv_rev', 1)
            ->assertJsonPath('data.inv_uuid', 'dev-a-1');
        $this->assertEquals(10.0, (float) $this->serverLine()->inv_qte);
    }

    public function test_same_request_retried_many_times_is_applied_once(): void
    {
        $payload = $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 1]);
        $this->api('POST', '/api/invontaies', $payload)->assertStatus(201);

        for ($i = 0; $i < 3; $i++) {
            $this->api('POST', '/api/invontaies', $payload)
                ->assertStatus(200)
                ->assertJsonPath('code', 'already_applied')
                ->assertJsonPath('data.inv_rev', 1);
        }
        $this->assertSame(1, (int) $this->serverLine()->inv_rev);
    }

    public function test_newer_edit_from_the_same_device_record_is_applied_even_after_a_lost_response(): void
    {
        // First upload applied but the phone never saw the response (base_rev stays null).
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 1]))->assertStatus(201);

        $this->api('POST', '/api/invontaies', $this->line([
            'inv_uuid' => 'dev-a-1', 'inv_client_rev' => 2, 'inv_exp' => '12', 'inv_qte' => 12,
        ]))->assertStatus(200)->assertJsonPath('code', 'updated')->assertJsonPath('data.inv_rev', 2);

        $this->assertEquals(12.0, (float) $this->serverLine()->inv_qte);
    }

    public function test_older_edit_arriving_after_a_newer_one_does_not_overwrite_it(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 2, 'inv_exp' => '20', 'inv_qte' => 20]))->assertStatus(201);
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 1, 'inv_exp' => '5', 'inv_qte' => 5]))
            ->assertStatus(200)
            ->assertJsonPath('code', 'already_applied');

        $this->assertEquals(20.0, (float) $this->serverLine()->inv_qte);
    }

    public function test_two_devices_in_different_orders_never_lose_the_newer_value(): void
    {
        // Device B counts online first.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-b-1', 'inv_client_rev' => 1, 'inv_exp' => '30', 'inv_qte' => 30]))->assertStatus(201);

        // Device A was offline and never downloaded B's line (base_rev null).
        $res = $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 1, 'inv_exp' => '8', 'inv_qte' => 8]));
        $res->assertStatus(409)
            ->assertJsonPath('code', 'stale_revision')
            ->assertJsonPath('data.inv_qte', 30)
            ->assertJsonPath('data.inv_rev', 1);

        $this->assertEquals(30.0, (float) $this->serverLine()->inv_qte);
    }

    public function test_old_offline_device_with_stale_base_revision_is_rejected(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 1]))->assertStatus(201); // rev 1
        // Device B downloaded rev 1 and edited it (rev 2).
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-b-1', 'inv_client_rev' => 1, 'base_rev' => 1, 'inv_exp' => '15', 'inv_qte' => 15]))
            ->assertStatus(200)->assertJsonPath('data.inv_rev', 2);
        // Device C also had rev 1, edited offline, reconnects later.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-c-1', 'inv_client_rev' => 1, 'base_rev' => 1, 'inv_exp' => '3', 'inv_qte' => 3]))
            ->assertStatus(409)->assertJsonPath('data.inv_qte', 15);

        $this->assertEquals(15.0, (float) $this->serverLine()->inv_qte);
    }

    public function test_explicit_resolution_with_current_base_revision_is_accepted(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-b-1', 'inv_client_rev' => 1, 'inv_qte' => 30, 'inv_exp' => '30']))->assertStatus(201);
        // Employee on device A chose "keep my value": client resends with the server's revision.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_qte' => 8, 'inv_exp' => '8']))
            ->assertStatus(200)->assertJsonPath('data.inv_rev', 2);
        $this->assertEquals(8.0, (float) $this->serverLine()->inv_qte);
    }

    public function test_lines_of_different_rounds_are_separate_records(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'a', 'inv_client_rev' => 1, 'inv_pntg_no' => 1]))->assertStatus(201);
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'b', 'inv_client_rev' => 1, 'inv_pntg_no' => 2, 'inv_qte' => 4, 'inv_exp' => '4']))->assertStatus(201);
        $this->assertSame(2, DB::table('invontaie')->count());
        $this->assertEquals(10.0, (float) DB::table('invontaie')->where('inv_pntg_no', 1)->value('inv_qte'));
    }

    public function test_legacy_client_keeps_last_write_wins_on_legacy_lines(): void
    {
        $this->allowLegacyClients();
        $this->legacyApi('POST', '/api/invontaies', $this->line())->assertStatus(201);
        $this->legacyApi('POST', '/api/invontaies', $this->line(['inv_exp' => '11', 'inv_qte' => 11]))->assertStatus(200);
        $this->assertEquals(11.0, (float) $this->serverLine()->inv_qte);
        $this->assertSame(2, (int) $this->serverLine()->inv_rev);
    }

    public function test_legacy_client_cannot_overwrite_a_revision_managed_line(): void
    {
        $this->allowLegacyClients();
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 1, 'inv_qte' => 9, 'inv_exp' => '9']))->assertStatus(201);
        $this->legacyApi('POST', '/api/invontaies', $this->line(['inv_qte' => 1, 'inv_exp' => '1']))
            ->assertStatus(409)->assertJsonPath('code', 'upgrade_required');
        $this->assertEquals(9.0, (float) $this->serverLine()->inv_qte);
    }

    public function test_back_office_correction_bumps_revision_and_blocks_stale_phone(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 1]))->assertStatus(201);
        $invNo = $this->serverLine()->inv_no;

        $this->asAdmin('POST', "/api/invontaies/{$invNo}", ['inv_exp' => '50', 'inv_qte' => 50])
            ->assertStatus(200)->assertJsonPath('data.inv_exp', '50')->assertJsonPath('data.inv_corrected', true);
        $this->assertSame(2, (int) $this->serverLine()->inv_rev);

        // The phone edits its older copy (based on rev 1): must not erase the correction.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'dev-a-1', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_qte' => 2, 'inv_exp' => '2']))
            ->assertStatus(409);
        $this->assertEquals(50.0, (float) $this->serverLine()->inv_qte);
    }

    public function test_update_of_unknown_line_returns_404(): void
    {
        $this->asAdmin('POST', '/api/invontaies/999', ['inv_exp' => '1'])->assertStatus(404);
    }

    public function test_invalid_inventory_data_returns_422_with_field_errors(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_qte' => 'abc', 'inv_exp' => '']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['inv_qte', 'inv_exp']);
        $this->assertSame(0, DB::table('invontaie')->count());
    }

    public function test_deleted_product_returns_422_on_product_field(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_prd_no' => 'GONE']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['inv_prd_no']);
    }

    public function test_index_exposes_revision_for_clients(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'a', 'inv_client_rev' => 1]))->assertStatus(201);
        $this->api('GET', '/api/invontaies?usr_no=7&lemp_no=1&pntg_no=1')
            ->assertStatus(200)
            ->assertJsonPath('0.inv_rev', 1)
            ->assertJsonPath('0.inv_prd_no', 'P1')
            ->assertJsonPath('0.inv_date', '2026-12-01 10:00:00');
    }
}
