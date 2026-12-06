<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Pre-deployment audit of the inventory sync protocol.
 *
 * test_gap_* tests assert the CURRENT behaviour of a known weakness so the
 * suite documents it; they are not desired behaviour.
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

    public function test_gap_same_uuid_without_client_rev_skips_revision_check(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 5]))->assertStatus(201);
        // A malformed/partial client (uuid but no client_rev) is applied unconditionally.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_qte' => 1, 'inv_exp' => '1']))->assertStatus(200)
            ->assertJsonPath('code', 'updated');
    }

    // ---- Scenario 8: old APKs ----

    public function test_old_apk_create_and_update_still_succeed_on_legacy_lines(): void
    {
        $legacy = $this->line();
        $res = $this->api('POST', '/api/invontaies', $legacy);
        $this->assertContains($res->status(), [200, 201], 'old APK accepts 200 or 201');
        $this->api('POST', '/api/invontaies', $this->line(['inv_qte' => 11, 'inv_exp' => '11']))->assertStatus(200);
        $this->assertEquals(11.0, (float) $this->only()->inv_qte);
        $this->assertSame(2, (int) $this->only()->inv_rev, 'legacy writes bump the revision');
    }

    public function test_old_apk_cannot_overwrite_a_line_written_by_new_apk(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1, 'inv_qte' => 50, 'inv_exp' => '50']))->assertStatus(201);
        $this->api('POST', '/api/invontaies', $this->line(['inv_qte' => 1, 'inv_exp' => '1']))->assertStatus(409);
        $this->assertEquals(50.0, (float) $this->only()->inv_qte);
    }

    public function test_new_apk_with_stale_base_after_legacy_write_conflicts(): void
    {
        $this->api('POST', '/api/invontaies', $this->line())->assertStatus(201);           // rev 1 (legacy)
        $this->api('POST', '/api/invontaies', $this->line(['inv_qte' => 12, 'inv_exp' => '12']))->assertStatus(200); // rev 2 (legacy)
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'N', 'inv_client_rev' => 1, 'base_rev' => 1, 'inv_qte' => 5, 'inv_exp' => '5']))
            ->assertStatus(409);
    }

    public function test_gap_old_apk_overwrites_a_back_office_correction(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $id = $this->only()->inv_no;
        $this->api('POST', "/api/invontaies/{$id}", ['inv_exp' => '40', 'inv_qte' => 40])->assertStatus(200);
        // An old APK still holding a pending value from before the correction:
        $this->api('POST', '/api/invontaies', $this->line(['inv_qte' => 9, 'inv_exp' => '9']))->assertStatus(200);
        $this->assertEquals(9.0, (float) $this->only()->inv_qte, 'GAP: correction silently overwritten by legacy client');
    }

    public function test_new_apk_cannot_overwrite_a_back_office_correction(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $id = $this->only()->inv_no;
        $this->api('POST', "/api/invontaies/{$id}", ['inv_exp' => '40', 'inv_qte' => 40])->assertStatus(200);
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 2, 'base_rev' => 1, 'inv_qte' => 9, 'inv_exp' => '9']))
            ->assertStatus(409)->assertJsonPath('data.inv_qte', 40);
    }

    // ---- Windows / back-office correction: inv_exp vs inv_qte ----

    public function test_gap_correction_of_inv_exp_only_leaves_inv_qte_stale(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $id = $this->only()->inv_no;
        $this->api('POST', "/api/invontaies/{$id}", ['inv_exp' => '5*4'])->assertStatus(200);
        $row = $this->only();
        $this->assertSame('5*4', $row->inv_exp);
        $this->assertEquals(10.0, (float) $row->inv_qte, 'GAP: inv_qte (10) no longer matches inv_exp (20)');
    }

    // ---- Scenario 10: authorization / ownership ----

    public function test_gap_any_key_holder_can_write_for_another_employee(): void
    {
        DB::table('users')->insert(['usr_no' => 8, 'usr_nom' => 'autre', 'usr_pas' => bcrypt('x'), 'usr_pntg' => 2, 'usr_lemp' => 2, 'created_at' => now(), 'updated_at' => now()]);
        // Employee 7's phone posts a line for employee 8, in a context not assigned to 8.
        $this->api('POST', '/api/invontaies', $this->line(['inv_usr_no' => 8, 'inv_lemp_no' => 1, 'inv_pntg_no' => 1, 'inv_uuid' => 'X', 'inv_client_rev' => 1]))
            ->assertStatus(201);
    }

    public function test_gap_any_key_holder_can_read_and_delete_all_lines(): void
    {
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'A', 'inv_client_rev' => 1]))->assertStatus(201);
        $this->api('GET', '/api/invontaies')->assertStatus(200)->assertJsonCount(1);
        $id = $this->only()->inv_no;
        $this->api('DELETE', "/api/invontaies/{$id}")->assertStatus(200);
        $this->assertSame(0, DB::table('invontaie')->count());
    }

    public function test_gap_any_key_holder_can_change_another_users_password(): void
    {
        $this->api('POST', '/api/user/update', ['usr_no' => 7, 'usr_nom' => 'employe', 'usr_pas' => 'hijack', 'usr_pntg' => 1, 'usr_lemp' => 1])
            ->assertStatus(200);
        $this->assertTrue(Hash::check('hijack', DB::table('users')->where('usr_no', 7)->value('usr_pas')));
    }

    public function test_requests_without_key_are_rejected_everywhere(): void
    {
        foreach ([['GET', '/api/invontaies'], ['POST', '/api/invontaies'], ['DELETE', '/api/invontaies/1'], ['POST', '/api/user/update'], ['GET', '/api/user']] as [$m, $u]) {
            $this->api($m, $u, [], null)->assertStatus(401);
        }
    }
}
