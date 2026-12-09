<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * Remote deletions (docs/SYNC_PROTOCOL.md, "Deletions and the change feed").
 *
 * Before this protocol (verified on the previous code): DELETE removed the
 * row; the next upload of an outdated phone copy recreated it silently
 * (201, rev 1), a replayed upload too, and phones were never told.
 */
class RemoteDeletionTest extends ApiTestCase
{
    private function line(array $o = []): array
    {
        return array_merge([
            'inv_lemp_no' => 1, 'inv_pntg_no' => 1, 'inv_prd_no' => 'P1',
            'inv_exp' => '100', 'inv_qte' => 100, 'inv_uuid' => 'phone-a', 'inv_client_rev' => 1,
        ], $o);
    }

    /** Steps 1-3 of the audit scenario: 100 then 120 confirmed by the server. Returns inv_no. */
    private function confirmed120(): int
    {
        $no = $this->api('POST', '/api/invontaies', $this->line())->assertCreated()->json('data.inv_no');
        $this->api('POST', '/api/invontaies', $this->line(['inv_exp' => '120', 'inv_qte' => 120, 'inv_client_rev' => 2, 'base_rev' => 1]))
            ->assertOk()->assertJsonPath('code', 'updated')->assertJsonPath('data.inv_rev', 2);
        return $no;
    }

    private function feed(int $since = 0, ?int $as = -1, int $limit = 500)
    {
        return $this->api('GET', "/api/invontaies/changes?since={$since}&limit={$limit}", [], self::KEY, $as);
    }

    public function test_deletion_is_a_tombstone_hidden_from_lists_and_published_in_the_feed(): void
    {
        $no = $this->confirmed120();
        $cursor = $this->feed()->assertOk()->json('next_since');

        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk()->assertJsonPath('code', 'deleted')
            ->assertJsonPath('data.inv_deleted', true)->assertJsonPath('data.inv_rev', 3);

        $this->assertSame(1, DB::table('invontaie')->count(), 'row kept as tombstone');
        $this->api('GET', '/api/invontaies?lemp_no=1&pntg_no=1')->assertOk()->assertJsonCount(0);
        $this->api('GET', "/api/invontaies/{$no}")->assertNotFound();

        $changes = $this->feed($cursor)->assertOk();
        $changes->assertJsonCount(1, 'data')->assertJsonPath('data.0.inv_no', $no)
            ->assertJsonPath('data.0.inv_deleted', true)->assertJsonPath('data.0.inv_rev', 3)
            ->assertJsonPath('data.0.inv_prd_no', 'P1');
        $this->assertGreaterThan($cursor, $changes->json('next_since'));
    }

    public function test_administrators_list_deleted_lines_and_restore_them(): void
    {
        $no = $this->confirmed120();
        $this->asAdmin('GET', '/api/invontaies?deleted=1')->assertOk()->assertJsonCount(0);
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk();

        $this->asAdmin('GET', '/api/invontaies?deleted=1')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.inv_no', $no)->assertJsonPath('0.inv_deleted', true)
            ->assertJsonPath('0.inv_exp', '120');
        $this->assertNotNull($this->asAdmin('GET', '/api/invontaies?deleted=1')->json('0.inv_deleted_at'));
        $this->asAdmin('GET', '/api/invontaies')->assertOk()->assertJsonCount(0);
        // Employees never get the deleted list.
        $this->api('GET', '/api/invontaies?deleted=1')->assertForbidden();

        $this->asAdmin('POST', "/api/invontaies/{$no}/restore")->assertOk()->assertJsonPath('code', 'restored');
        $this->asAdmin('GET', '/api/invontaies?deleted=1')->assertOk()->assertJsonCount(0);
        $this->asAdmin('GET', '/api/invontaies')->assertOk()->assertJsonCount(1)->assertJsonPath('0.inv_exp', '120');
    }

    public function test_outdated_pending_edit_does_not_recreate_a_deleted_line(): void
    {
        $no = $this->confirmed120();
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk();

        // The phone edited its copy (based on rev 2) before learning of the deletion.
        $this->api('POST', '/api/invontaies', $this->line(['inv_exp' => '130', 'inv_qte' => 130, 'inv_client_rev' => 3, 'base_rev' => 2]))
            ->assertStatus(409)->assertJsonPath('code', 'deleted_on_server')
            ->assertJsonPath('data.inv_deleted', true)->assertJsonPath('data.inv_rev', 3);

        $row = DB::table('invontaie')->where('inv_no', $no)->first();
        $this->assertNotNull($row->inv_deleted_at);
        $this->assertEquals(120.0, (float) $row->inv_qte, 'tombstone keeps the last confirmed value');
        $this->assertSame(1, DB::table('invontaie')->count());
    }

    public function test_replay_of_an_already_confirmed_upload_after_deletion_does_not_recreate_it(): void
    {
        $no = $this->confirmed120();
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk();

        foreach ([1, 2] as $clientRev) { // lost answers, retried
            $this->api('POST', '/api/invontaies', $this->line(['inv_exp' => '120', 'inv_qte' => 120, 'inv_client_rev' => $clientRev, 'base_rev' => $clientRev === 1 ? null : 1]))
                ->assertStatus(409)->assertJsonPath('code', 'deleted_on_server');
        }
        $this->assertNotNull(DB::table('invontaie')->value('inv_deleted_at'));
    }

    public function test_admin_deletion_wins_over_an_offline_edit_even_when_the_phone_insists(): void
    {
        // Reported 2026-12-09: the phone edited the line offline, the
        // administrator deleted it, and the upload brought it back.
        $no = $this->confirmed120();
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk();
        $tombRev = $this->api('POST', '/api/invontaies', $this->line(['inv_exp' => '130', 'inv_qte' => 130, 'inv_client_rev' => 3, 'base_rev' => 2, 'base_no' => $no]))
            ->assertStatus(409)->assertJsonPath('code', 'deleted_on_server')->json('data.inv_rev');

        // App 1.3.0 then resent its value based on the tombstone revision: refused now.
        $this->api('POST', '/api/invontaies', $this->line(['inv_exp' => '130', 'inv_qte' => 130, 'inv_client_rev' => 4, 'base_rev' => $tombRev, 'base_no' => $no]))
            ->assertStatus(409)->assertJsonPath('code', 'deleted_on_server');
        $this->api('POST', '/api/invontaies', $this->line(['inv_exp' => '130', 'inv_qte' => 130, 'inv_client_rev' => 5, 'base_rev' => $tombRev]))
            ->assertStatus(409)->assertJsonPath('code', 'deleted_on_server');

        $row = DB::table('invontaie')->where('inv_no', $no)->first();
        $this->assertNotNull($row->inv_deleted_at, 'still deleted');
        $this->assertEquals(120.0, (float) $row->inv_qte);
        $this->api('GET', '/api/invontaies')->assertJsonCount(0);
    }

    public function test_a_new_count_after_the_deletion_is_stored(): void
    {
        $no = $this->confirmed120();
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk();

        // The phone dropped its copy, then the employee counted the product again.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'phone-a-recount', 'inv_exp' => '40', 'inv_qte' => 40]))
            ->assertCreated()->assertJsonPath('code', 'created')->assertJsonPath('data.inv_deleted', false)
            ->assertJsonPath('data.inv_qte', 40)->assertJsonPath('data.inv_no', $no);
        $this->assertSame(1, DB::table('invontaie')->count(), 'same row, not a duplicate');
        $this->api('GET', '/api/invontaies')->assertJsonCount(1);
    }

    public function test_another_device_with_a_stale_tombstone_revision_cannot_restore(): void
    {
        $no = $this->confirmed120();
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk();          // rev 3
        $this->asAdmin('POST', "/api/invontaies/{$no}/restore")->assertOk();    // rev 4
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk();          // rev 5
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'phone-b', 'inv_exp' => '7', 'inv_qte' => 7, 'base_rev' => 3]))
            ->assertStatus(409)->assertJsonPath('code', 'deleted_on_server')->assertJsonPath('data.inv_rev', 5);
    }

    public function test_line_deleted_outside_the_api_is_detected_and_only_recreated_explicitly(): void
    {
        $no = $this->confirmed120();
        DB::table('invontaie')->delete(); // manual SQL delete: no tombstone

        $this->api('POST', '/api/invontaies', $this->line(['inv_exp' => '130', 'inv_qte' => 130, 'inv_client_rev' => 3, 'base_rev' => 2, 'base_no' => $no]))
            ->assertStatus(409)->assertJsonPath('code', 'deleted_on_server')
            ->assertJsonPath('data.inv_rev', null)->assertJsonPath('data.inv_prd_no', 'P1');
        $this->assertSame(0, DB::table('invontaie')->count());

        // Explicit "recreate" decision: base_rev = 0.
        $this->api('POST', '/api/invontaies', $this->line(['inv_exp' => '130', 'inv_qte' => 130, 'inv_client_rev' => 4, 'base_rev' => 0]))
            ->assertCreated()->assertJsonPath('data.inv_rev', 1);
    }

    public function test_row_migrated_from_an_old_apk_without_server_number_is_still_created(): void
    {
        // Schema v3 of the app gave every pending 1.0.0 row base_rev 1, even
        // counts that never reached the server: without base_no it is a
        // creation, as before.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'migrated', 'base_rev' => 1]))
            ->assertCreated()->assertJsonPath('data.inv_rev', 1);
    }

    public function test_copy_of_a_replaced_line_is_detected_by_its_server_number(): void
    {
        $oldNo = $this->confirmed120();
        DB::table('invontaie')->delete();                                      // deleted outside the API
        $newNo = $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'phone-b', 'inv_exp' => '5', 'inv_qte' => 5]))
            ->assertCreated()->json('data.inv_no');                             // new line, rev 1 again
        $this->assertNotSame($oldNo, $newNo);

        // Phone A's copy says base_rev 1 (matches by accident) but came from line $oldNo.
        $this->api('POST', '/api/invontaies', $this->line(['inv_exp' => '9', 'inv_qte' => 9, 'inv_client_rev' => 3, 'base_rev' => 1, 'base_no' => $oldNo]))
            ->assertStatus(409)->assertJsonPath('code', 'stale_revision')->assertJsonPath('data.inv_qte', 5);
        $this->assertEquals(5.0, (float) DB::table('invontaie')->value('inv_qte'));
    }

    public function test_legacy_client_cannot_recreate_a_deleted_line(): void
    {
        $this->allowLegacyClients();
        $no = $this->legacyApi('POST', '/api/invontaies', ['inv_usr_no' => 7] + $this->line(['inv_uuid' => null, 'inv_client_rev' => null]))
            ->assertCreated()->json('data.inv_no');
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk();
        $this->legacyApi('POST', '/api/invontaies', ['inv_usr_no' => 7] + $this->line(['inv_uuid' => null, 'inv_client_rev' => null, 'inv_exp' => '1', 'inv_qte' => 1]))
            ->assertStatus(409)->assertJsonPath('code', 'deleted_on_server');
        $this->assertNotNull(DB::table('invontaie')->value('inv_deleted_at'));
    }

    public function test_admin_delete_is_idempotent_guarded_and_restorable(): void
    {
        $no = $this->confirmed120();
        $this->asAdmin('DELETE', "/api/invontaies/{$no}", ['base_rev' => 1])->assertStatus(409)->assertJsonPath('code', 'stale_revision');
        $this->assertNull(DB::table('invontaie')->value('inv_deleted_at'));

        $this->asAdmin('DELETE', "/api/invontaies/{$no}", ['base_rev' => 2])->assertOk()->assertJsonPath('code', 'deleted');
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk()->assertJsonPath('code', 'already_deleted')->assertJsonPath('data.inv_rev', 3);
        $this->asAdmin('POST', "/api/invontaies/{$no}", ['inv_exp' => '1'])->assertStatus(409)->assertJsonPath('code', 'deleted_on_server');

        $this->asAdmin('POST', "/api/invontaies/{$no}/restore")->assertOk()
            ->assertJsonPath('data.inv_deleted', false)->assertJsonPath('data.inv_qte', 120)->assertJsonPath('data.inv_rev', 4);
        $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk(); // employee cannot: see SyncAuditTest
    }

    public function test_feed_is_ordered_paged_and_resumable(): void
    {
        foreach (['P1', 'P2'] as $i => $prd) {
            $this->api('POST', '/api/invontaies', $this->line(['inv_prd_no' => $prd, 'inv_uuid' => "u{$i}"]))->assertCreated();
        }
        $p1 = DB::table('invontaie')->where('inv_prd_no', 'P1')->value('inv_no');
        $this->asAdmin('POST', "/api/invontaies/{$p1}", ['inv_exp' => '50'])->assertOk();
        $this->asAdmin('DELETE', "/api/invontaies/{$p1}")->assertOk();

        // 4 changes on 2 lines; each line appears once, at its latest change.
        $all = $this->feed(0)->assertOk()->json();
        $this->assertCount(2, $all['data']);
        $this->assertSame(['P2', 'P1'], array_column($all['data'], 'inv_prd_no'));
        $this->assertTrue($all['data'][1]['inv_deleted']);
        $seqs = array_column($all['data'], 'inv_seq');
        $this->assertSame($seqs, array_values(array_unique($seqs)));
        $this->assertSame(max($seqs), $all['next_since']);
        $this->assertFalse($all['has_more']);

        // Page by page: same result, cursor moves only forward.
        $first = $this->feed(0, -1, 1)->assertOk()->json();
        $this->assertTrue($first['has_more']);
        $this->assertSame('P2', $first['data'][0]['inv_prd_no']);
        $second = $this->feed($first['next_since'], -1, 1)->json();
        $this->assertSame('P1', $second['data'][0]['inv_prd_no']);
        $this->assertFalse($second['has_more']);

        // Nothing new: empty page, cursor unchanged.
        $this->feed($second['next_since'])->assertJsonCount(0, 'data')->assertJsonPath('next_since', $second['next_since']);
    }

    public function test_device_offline_for_a_long_time_receives_every_deletion(): void
    {
        $cursor = $this->feed(0)->json('next_since');
        $products = [];
        for ($i = 0; $i < 30; $i++) {
            DB::table('products')->insert(['prd_no' => "X{$i}", 'prd_nom' => "X{$i}"]);
            $this->api('POST', '/api/invontaies', $this->line(['inv_prd_no' => "X{$i}", 'inv_uuid' => "x{$i}"]))->assertCreated();
            $products[] = "X{$i}";
        }
        // Weeks of activity while the phone is off: every other line deleted, others edited.
        foreach (DB::table('invontaie')->orderBy('inv_no')->pluck('inv_no') as $k => $no) {
            $k % 2 === 0
                ? $this->asAdmin('DELETE', "/api/invontaies/{$no}")->assertOk()
                : $this->asAdmin('POST', "/api/invontaies/{$no}", ['inv_exp' => '1'])->assertOk();
        }

        $received = [];
        do {
            $page = $this->feed($cursor, -1, 7)->assertOk()->json();
            foreach ($page['data'] as $c) {
                $received[$c['inv_prd_no']] = $c['inv_deleted'];
            }
            $cursor = $page['next_since'];
        } while ($page['has_more']);

        $this->assertCount(30, $received);
        $this->assertSame(15, count(array_filter($received)));
    }

    public function test_feed_is_scoped_to_the_employee(): void
    {
        $this->confirmed120();
        $this->asEmployee(8, 'POST', '/api/invontaies', $this->line(['inv_usr_no' => 8, 'inv_uuid' => 'b']))->assertCreated();

        $this->feed(0)->assertJsonCount(1, 'data')->assertJsonPath('data.0.inv_usr_no', 7);
        $this->api('GET', '/api/invontaies/changes?usr_no=8')->assertForbidden()->assertJsonPath('code', 'forbidden_employee');
        $this->feed(0, self::ADMIN)->assertJsonCount(2, 'data');
        $this->api('GET', '/api/invontaies/changes?usr_no=8', [], self::KEY, self::ADMIN)->assertJsonCount(1, 'data');
    }

    public function test_change_numbers_strictly_increase_with_every_write(): void
    {
        $seq = [];
        $seq[] = $this->api('POST', '/api/invontaies', $this->line())->json('data.inv_seq');
        $seq[] = $this->api('POST', '/api/invontaies', $this->line(['inv_client_rev' => 2, 'inv_exp' => '2', 'inv_qte' => 2]))->json('data.inv_seq');
        $no = DB::table('invontaie')->value('inv_no');
        $seq[] = $this->asAdmin('POST', "/api/invontaies/{$no}", ['inv_exp' => '3'])->json('data.inv_seq');
        $seq[] = $this->asAdmin('DELETE', "/api/invontaies/{$no}")->json('data.inv_seq');
        $seq[] = $this->asAdmin('POST', "/api/invontaies/{$no}/restore")->json('data.inv_seq');
        // A replay changes nothing and keeps the number.
        $sorted = $seq;
        sort($sorted);
        $this->assertSame($sorted, $seq);
        $this->assertSame(count($seq), count(array_unique($seq)));
    }

    public function test_catalog_items_in_use_are_not_deleted(): void
    {
        $this->confirmed120();
        DB::table('gestqr')->insert(['gqr_no' => 1, 'gqr_lemp_no' => 1, 'gqr_usr_no' => 7, 'gqr_prd_no' => 'P1', 'gqr_date' => now()]);

        $this->asAdmin('DELETE', '/api/products/P1')->assertStatus(409)->assertJsonPath('code', 'in_use')
            ->assertJsonPath('usage.invontaie', 1)->assertJsonPath('usage.gestqr', 1);
        $this->asAdmin('DELETE', '/api/lemplacements/1')->assertStatus(409)->assertJsonPath('code', 'in_use');
        $this->asAdmin('DELETE', '/api/pointages/1')->assertStatus(409)->assertJsonPath('code', 'in_use');
        $this->assertSame(1, DB::table('products')->where('prd_no', 'P1')->count());
        $this->assertSame(1, DB::table('gestqr')->count(), 'QR records not cascade-deleted');

        $this->asAdmin('DELETE', '/api/products/P2')->assertOk(); // unused: deleted as before
    }

    public function test_line_of_a_product_removed_outside_the_api_keeps_its_identity_in_lists(): void
    {
        $this->confirmed120();
        DB::table('products')->where('prd_no', 'P1')->delete(); // manual delete (FK checks off in SQLite tests)

        $this->api('GET', '/api/invontaies?lemp_no=1&pntg_no=1')->assertOk()
            ->assertJsonPath('0.inv_prd_no', 'P1')->assertJsonPath('0.inv_lemp_no', 1)->assertJsonPath('0.inv_qte', 120);
    }
}
