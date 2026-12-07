<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Pre-deployment audit of the inventory sync protocol. The former test_gap_*
 * tests (weaknesses found by the audit) now assert the corrected behaviour.
 */
class SyncAuditTest extends ApiTestCase
{
    private function line(array $o = []): array
    {
        return array_merge([
            'inv_lemp_no' => 1, 'inv_pntg_no' => 1, 'inv_usr_no' => 7, 'inv_prd_no' => 'P1',
            'inv_exp' => '10', 'inv_qte' => 10, 'inv_date' => '2026-12-01T10:00:00',
        ], $o);
    }

    private function only(): object
    {
        $rows = DB::table('invontaie')->get();
        $this->assertCount(1, $rows, 'exactly one server line per identity');
        return $rows->first();
    }

    /** Phone A created the line (rev 1); phone B downloaded it. */
    private function seedSharedLine(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
    }

    // ---- Scenario 1 + 2: two phones offline, both reconnect orders ----

    public function test_two_phones_offline_a_then_b(): void
    {
        $this->seedSharedLine();
        $a = $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_exp' => '20', 'inv_qte' => 20]);
        $b = $this->line(['inv_uuid' => 'B', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_exp' => '30', 'inv_qte' => 30]);

        $this->api('POST', '/api/invontaies', $a)->assertStatus(200)->assertJsonPath('data.inv_rev', 2);
        $this->api('POST', '/api/invontaies', $b)->assertStatus(409)
            ->assertJsonPath('code', 'stale_revision')
            ->assertJsonPath('data.inv_qte', 20)
            ->assertJsonPath('data.inv_rev', 2);
        // B retries without resolving: still refused, server value unchanged.
        $this->api('POST', '/api/invontaies', $b)->assertStatus(409);
        $this->assertEquals(20.0, (float) $this->only()->inv_qte);
    }

    public function test_two_phones_offline_b_then_a(): void
    {
        $this->seedSharedLine();
        $a = $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_exp' => '20', 'inv_qte' => 20]);
        $b = $this->line(['inv_uuid' => 'B', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_exp' => '30', 'inv_qte' => 30]);

        $this->api('POST', '/api/invontaies', $b)->assertStatus(200)->assertJsonPath('data.inv_rev', 2);
        // A was the previous writer but B wrote since: A must NOT get the same-writer shortcut.
        $this->api('POST', '/api/invontaies', $a)->assertStatus(409)->assertJsonPath('data.inv_qte', 30);
        $this->assertEquals(30.0, (float) $this->only()->inv_qte);
    }

    public function test_keep_mine_resolution_after_conflict_is_accepted_once(): void
    {
        $this->test_two_phones_offline_a_then_b();
        // B chose "Envoyer ma valeur": resend based on the revision it was shown.
        $resolved = $this->line(['inv_uuid' => 'B', 'inv_client_rev' => 3, 'base_rev' => 2, 'inv_exp' => '30', 'inv_qte' => 30]);
        $this->api('POST', '/api/invontaies', $resolved)->assertStatus(200)->assertJsonPath('data.inv_rev', 3);
        // A, still holding rev 2 offline, can no longer overwrite B's decision.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 3, 'base_rev' => 2, 'inv_qte' => 25, 'inv_exp' => '25']))
            ->assertStatus(409);
        $this->assertEquals(30.0, (float) $this->only()->inv_qte);
    }

    public function test_resolution_based_on_an_outdated_snapshot_conflicts_again(): void
    {
        $this->test_two_phones_offline_a_then_b();
        // Meanwhile A edits again (rev 3).
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 3, 'base_rev' => 2, 'inv_qte' => 21, 'inv_exp' => '21']))->assertStatus(200);
        // B resolves "keep mine" against the rev-2 snapshot it was shown.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'B', 'inv_client_rev' => 3, 'base_rev' => 2, 'inv_qte' => 30, 'inv_exp' => '30']))
            ->assertStatus(409)->assertJsonPath('data.inv_qte', 21);
    }

    // ---- Scenario 4: retries never duplicate or mis-acknowledge ----

    public function test_parallel_style_retries_of_creation_make_one_line(): void
    {
        $p = $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]);
        $this->api('POST', '/api/invontaies', $p)->assertStatus(201);
        for ($i = 0; $i < 5; $i++) {
            $this->api('POST', '/api/invontaies', $p)->assertStatus(200)->assertJsonPath('code', 'already_applied');
        }
        $this->assertSame(1, (int) $this->only()->inv_rev);
    }

    public function test_late_older_edit_does_not_overwrite_newer_one(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 3, 'base_rev' => 1, 'inv_qte' => 33, 'inv_exp' => '33']))->assertStatus(200);
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_qte' => 22, 'inv_exp' => '22']))
            ->assertStatus(200)->assertJsonPath('code', 'already_applied')->assertJsonPath('data.inv_qte', 33);
        $this->assertEquals(33.0, (float) $this->only()->inv_qte);
    }

    public function test_another_device_with_same_client_rev_is_not_a_replay(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'B', 'inv_client_rev' => 1, 'inv_qte' => 99, 'inv_exp' => '99']))
            ->assertStatus(409);
        $this->assertEquals(10.0, (float) $this->only()->inv_qte);
    }

    public function test_uuid_without_client_rev_is_rejected(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 5]))->assertStatus(201);
        // Formerly applied without any revision check (audit GAP).
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_qte' => 1, 'inv_exp' => '1']))
            ->assertStatus(422)->assertJsonValidationErrors(['inv_client_rev']);
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => null, 'inv_qte' => 1, 'inv_exp' => '1']))
            ->assertStatus(422);
        $this->assertEquals(10.0, (float) $this->only()->inv_qte);
    }

    // ---- Scenario 8: old APKs ----

    public function test_old_apk_create_and_update_still_succeed_on_legacy_lines(): void
    {
        $this->allowLegacyClients();
        $res = $this->legacyApi('POST', '/api/invontaies', $this->line());
        $this->assertContains($res->status(), [200, 201], 'old APK accepts 200 or 201');
        $this->legacyApi('POST', '/api/invontaies', $this->line(['inv_qte' => 11, 'inv_exp' => '11']))->assertStatus(200);
        $this->assertEquals(11.0, (float) $this->only()->inv_qte);
        $this->assertSame(2, (int) $this->only()->inv_rev, 'legacy writes bump the revision');
    }

    public function test_old_apk_cannot_overwrite_a_line_written_by_new_apk(): void
    {
        $this->allowLegacyClients();
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1, 'inv_qte' => 50, 'inv_exp' => '50']))->assertStatus(201);
        $this->legacyApi('POST', '/api/invontaies', $this->line(['inv_qte' => 1, 'inv_exp' => '1']))
            ->assertStatus(409)->assertJsonPath('code', 'upgrade_required');
        $this->assertEquals(50.0, (float) $this->only()->inv_qte);
    }

    public function test_new_apk_with_stale_base_after_legacy_write_conflicts(): void
    {
        $this->allowLegacyClients();
        $this->legacyApi('POST', '/api/invontaies', $this->line())->assertStatus(201);           // rev 1 (legacy)
        $this->legacyApi('POST', '/api/invontaies', $this->line(['inv_qte' => 12, 'inv_exp' => '12']))->assertStatus(200); // rev 2 (legacy)
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'N', 'inv_client_rev' => 1, 'base_rev' => 1, 'inv_qte' => 5, 'inv_exp' => '5']))
            ->assertStatus(409);
    }

    public function test_old_apk_cannot_overwrite_a_back_office_correction(): void
    {
        $this->allowLegacyClients();
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $id = $this->only()->inv_no;
        $this->asAdmin('POST', "/api/invontaies/{$id}", ['inv_exp' => '40', 'inv_qte' => 40])->assertStatus(200);
        // An old APK still holding a pending value from before the correction
        // (formerly overwrote it silently: audit GAP).
        $this->legacyApi('POST', '/api/invontaies', $this->line(['inv_qte' => 9, 'inv_exp' => '9']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'correction_protected')
            ->assertJsonPath('data.inv_qte', 40)
            ->assertJsonPath('data.inv_corrected', true);
        $row = $this->only();
        $this->assertEquals(40.0, (float) $row->inv_qte);
        $this->assertNotNull($row->inv_corrected_at);
        $this->assertSame(self::ADMIN, (int) $row->inv_corrected_by);
    }

    public function test_correction_on_a_legacy_line_is_also_protected(): void
    {
        $this->allowLegacyClients();
        $this->legacyApi('POST', '/api/invontaies', $this->line())->assertStatus(201);
        $id = $this->only()->inv_no;
        $this->asAdmin('POST', "/api/invontaies/{$id}", ['inv_exp' => '7'])->assertStatus(200);
        $this->legacyApi('POST', '/api/invontaies', $this->line(['inv_qte' => 9, 'inv_exp' => '9']))->assertStatus(409);
        $this->assertEquals(7.0, (float) $this->only()->inv_qte);
    }

    public function test_new_apk_cannot_overwrite_a_back_office_correction(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $id = $this->only()->inv_no;
        $this->asAdmin('POST', "/api/invontaies/{$id}", ['inv_exp' => '40', 'inv_qte' => 40])->assertStatus(200);
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_qte' => 9, 'inv_exp' => '9']))
            ->assertStatus(409)->assertJsonPath('data.inv_qte', 40)->assertJsonPath('data.inv_corrected', true);
        // Having SEEN the correction (base_rev 2), the employee may still recount.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 3, 'base_rev' => 2, 'inv_qte' => 41, 'inv_exp' => '41']))
            ->assertStatus(200);
    }

    // ---- Windows / back-office correction: inv_exp vs inv_qte ----

    public function test_correction_of_inv_exp_only_recalculates_inv_qte(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $id = $this->only()->inv_no;
        // Formerly left inv_qte at 10 next to "5*4" (audit GAP).
        $this->asAdmin('POST', "/api/invontaies/{$id}", ['inv_exp' => '5*4'])
            ->assertStatus(200)->assertJsonPath('data.inv_qte', 20)->assertJsonPath('data.inv_rev', 2);
        $row = $this->only();
        $this->assertSame('5*4', $row->inv_exp);
        $this->assertEquals(20.0, (float) $row->inv_qte);
    }

    public function test_correction_with_mismatching_or_invalid_values_is_refused(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $id = $this->only()->inv_no;
        $this->asAdmin('POST', "/api/invontaies/{$id}", ['inv_exp' => '5*4', 'inv_qte' => 7])
            ->assertStatus(422)->assertJsonPath('code', 'quantity_mismatch');
        $this->asAdmin('POST', "/api/invontaies/{$id}", ['inv_exp' => '2*('])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_expression');
        $this->asAdmin('POST', "/api/invontaies/{$id}", ['inv_exp' => '2,5*2', 'inv_qte' => 5])->assertStatus(200);
        $this->assertEquals(5.0, (float) $this->only()->inv_qte);
    }

    public function test_correction_based_on_a_stale_revision_is_refused(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $id = $this->only()->inv_no;
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_qte' => 11, 'inv_exp' => '11']))->assertStatus(200);
        $this->asAdmin('POST', "/api/invontaies/{$id}", ['inv_exp' => '5', 'base_rev' => 1])
            ->assertStatus(409)->assertJsonPath('code', 'stale_revision')->assertJsonPath('data.inv_qte', 11);
    }

    // ---- Invalid expressions never become misleading quantities ----

    public function test_upload_with_invalid_or_mismatching_expression_is_refused(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1, 'inv_exp' => '2*(', 'inv_qte' => 0]))
            ->assertStatus(422)->assertJsonPath('code', 'invalid_expression');
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1, 'inv_exp' => '2*3', 'inv_qte' => 0]))
            ->assertStatus(422)->assertJsonPath('code', 'quantity_mismatch');
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1, 'inv_exp' => '2*3+1,5', 'inv_qte' => 7.5]))
            ->assertStatus(201);
    }

    // ---- Scenario 10: authorization / ownership ----

    public function test_requests_without_token_are_refused_when_legacy_clients_are_off(): void
    {
        $this->legacyApi('POST', '/api/invontaies', $this->line())->assertStatus(401)->assertJsonPath('code', 'token_required');
        $this->legacyApi('GET', '/api/invontaies')->assertStatus(401);
        $this->legacyApi('GET', '/api/user')->assertStatus(401);
        $this->api('GET', '/api/invontaies', [], self::KEY, null)->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer 999|forged'])->legacyApi('GET', '/api/user/me')->assertStatus(401);
        $this->assertSame(0, DB::table('invontaie')->count());
    }

    public function test_employee_cannot_write_for_another_employee(): void
    {
        // Formerly accepted for anyone holding the shared key (audit GAP).
        $this->api('POST', '/api/invontaies', $this->line(['inv_usr_no' => 8, 'inv_uuid' => 'X', 'inv_client_rev' => 1]))
            ->assertStatus(403)->assertJsonPath('code', 'forbidden_employee');
        $this->api('POST', '/api/gestqr', ['gqr_lemp_no' => 1, 'gqr_usr_no' => 8, 'gqr_prd_no' => 'P1'])
            ->assertStatus(403);
        $this->assertSame(0, DB::table('invontaie')->count());
        $this->assertSame(0, DB::table('gestqr')->count());
        // Without inv_usr_no the line is attributed to the token's employee.
        $payload = $this->line(['inv_uuid' => 'X', 'inv_client_rev' => 1]);
        unset($payload['inv_usr_no']);
        $this->api('POST', '/api/invontaies', $payload)->assertStatus(201)->assertJsonPath('data.inv_usr_no', 7);
    }

    public function test_employee_cannot_read_another_employees_records(): void
    {
        $this->asEmployee(8, 'POST', '/api/invontaies', $this->line(['inv_usr_no' => 8, 'inv_uuid' => 'B', 'inv_client_rev' => 1]))->assertStatus(201);
        $this->asEmployee(8, 'POST', '/api/gestqr', ['gqr_lemp_no' => 1, 'gqr_usr_no' => 8, 'gqr_prd_no' => 'P1'])->assertStatus(201);
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1, 'inv_prd_no' => 'P2']))->assertStatus(201);
        $theirs = DB::table('invontaie')->where('inv_usr_no', 8)->value('inv_no');

        $this->api('GET', '/api/invontaies')->assertStatus(200)->assertJsonCount(1)->assertJsonPath('0.inv_usr_no', 7);
        $this->api('GET', '/api/invontaies?usr_no=8')->assertStatus(403);
        $this->api('GET', "/api/invontaies/{$theirs}")->assertStatus(403);
        $this->api('GET', '/api/gestqr?usr_no=8')->assertStatus(403);
        $this->api('GET', '/api/gestqr/1/8')->assertStatus(403);
        $this->api('GET', '/api/gestqr')->assertStatus(404); // own list is empty
        $this->api('DELETE', '/api/gestqr/1/8/1')->assertStatus(403);
        // Administrators see everything.
        $this->asAdmin('GET', '/api/invontaies')->assertStatus(200)->assertJsonCount(2);
        $this->asAdmin('GET', '/api/gestqr/1/8')->assertStatus(200);
    }

    public function test_employee_cannot_update_or_delete_records(): void
    {
        $this->asEmployee(8, 'POST', '/api/invontaies', $this->line(['inv_usr_no' => 8, 'inv_uuid' => 'B', 'inv_client_rev' => 1]))->assertStatus(201);
        $id = DB::table('invontaie')->value('inv_no');
        $this->api('POST', "/api/invontaies/{$id}", ['inv_exp' => '1'])->assertStatus(403)->assertJsonPath('code', 'admin_required');
        $this->api('DELETE', "/api/invontaies/{$id}")->assertStatus(403);
        $this->asEmployee(8, 'DELETE', "/api/invontaies/{$id}")->assertStatus(403, 'not even their own line');
        $this->assertSame(1, DB::table('invontaie')->count());
        $this->asAdmin('DELETE', "/api/invontaies/{$id}")->assertStatus(200);
        // Kept as a tombstone (remote deletion protocol), hidden from lists.
        $this->assertNotNull(DB::table('invontaie')->where('inv_no', $id)->value('inv_deleted_at'));
        $this->asAdmin('GET', '/api/invontaies')->assertStatus(200)->assertJsonCount(0);
    }

    public function test_non_admins_cannot_perform_administrative_actions(): void
    {
        $actions = [
            ['GET', '/api/user', []],
            ['POST', '/api/user/register', ['usr_nom' => 'pirate', 'usr_pas' => 'x']],
            ['POST', '/api/user/update', ['usr_no' => 7, 'usr_nom' => 'employe', 'usr_pas' => 'hijack']],
            ['POST', '/api/products', ['prd_no' => 'P9', 'prd_nom' => 'x']],
            ['DELETE', '/api/products/P1', []],
            ['POST', '/api/products/import', []],
            ['POST', '/api/products/P1', ['prd_qte' => 99]],
            ['POST', '/api/lemplacements', ['lemp_nom' => 'x']],
            ['DELETE', '/api/lemplacements/1', []],
            ['POST', '/api/pointages', ['pntg_nom' => 'x']],
            ['DELETE', '/api/pointages/1', []],
        ];
        foreach ($actions as [$m, $u, $d]) {
            $this->api($m, $u, $d)->assertStatus(403);
        }
        $this->assertFalse(Hash::check('hijack', DB::table('users')->where('usr_no', 7)->value('usr_pas')));
        $this->assertSame(0, DB::table('users')->where('usr_nom', 'pirate')->count());
        $this->assertNull(DB::table('products')->where('prd_no', 'P1')->value('prd_qte'));
        // The mobile app's own product action (QR value) is still allowed.
        $this->api('POST', '/api/products/P1', ['prd_qr' => 'P1 / Produit 1'])->assertStatus(200);
    }

    public function test_only_an_admin_changes_passwords_and_it_ends_the_sessions(): void
    {
        $old = $this->tokenFor(7);
        // Formerly possible for anyone with the shared key (audit GAP).
        $this->asAdmin('POST', '/api/user/update', ['usr_no' => 7, 'usr_nom' => 'employe', 'usr_pas' => 'nouveau', 'usr_pntg' => 1, 'usr_lemp' => 1])
            ->assertStatus(200);
        $this->assertTrue(Hash::check('nouveau', DB::table('users')->where('usr_no', 7)->value('usr_pas')));
        $this->app['auth']->forgetGuards();
        $this->json('GET', '/api/user/me', [], ['X-API-KEY' => self::KEY, 'Authorization' => "Bearer {$old}"])
            ->assertStatus(401)->assertJsonPath('code', 'invalid_token');
    }

    public function test_legacy_transition_mode_cannot_grant_admin_rights(): void
    {
        $this->allowLegacyClients();
        $this->legacyApi('POST', '/api/user/register', ['usr_nom' => 'pirate', 'usr_pas' => 'x', 'usr_role' => 'admin'])->assertStatus(200);
        $this->assertSame('employee', DB::table('users')->where('usr_nom', 'pirate')->value('usr_role'));
        $this->legacyApi('POST', '/api/user/update', ['usr_no' => 7, 'usr_nom' => 'employe', 'usr_role' => 'admin'])->assertStatus(200);
        $this->assertSame('employee', DB::table('users')->where('usr_no', 7)->value('usr_role'));
        // An authenticated admin can.
        $this->asAdmin('POST', '/api/user/update', ['usr_no' => 8, 'usr_nom' => 'autre', 'usr_role' => 'admin'])->assertStatus(200);
        $this->assertSame('admin', DB::table('users')->where('usr_no', 8)->value('usr_role'));
    }

    public function test_requests_without_key_are_rejected_everywhere(): void
    {
        foreach ([['GET', '/api/invontaies'], ['POST', '/api/invontaies'], ['DELETE', '/api/invontaies/1'], ['POST', '/api/user/update'], ['GET', '/api/user'], ['POST', '/api/user/login']] as [$m, $u]) {
            $this->api($m, $u, [], null)->assertStatus(401);
        }
    }
}
