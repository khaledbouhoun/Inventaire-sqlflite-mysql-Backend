<?php

namespace Tests\Feature;

use App\Support\InventoryIdentityIndex;
use App\Support\SchemaInspector;
use Illuminate\Support\Facades\DB;

/**
 * Duplicate (emplacement, round, user, product) lines left by the old API:
 * the index migration never deletes or merges them; the maintenance
 * command only moves copies to an archive table when explicitly confirmed.
 */
class DuplicateIdentityTest extends ApiTestCase
{
    /** These tests commit (DDL / no wrapping transaction): see ApiTestCase. */
    protected bool $testsCommit = true;

    private function seedDuplicates(): void
    {
        InventoryIdentityIndex::drop();
        $row = ['inv_lemp_no' => 1, 'inv_pntg_no' => 1, 'inv_usr_no' => 7, 'inv_prd_no' => 'P1', 'inv_date' => now()];
        DB::table('invontaie')->insert([
            $row + ['inv_no' => 1, 'inv_exp' => '5', 'inv_qte' => 5],
            $row + ['inv_no' => 2, 'inv_exp' => '6', 'inv_qte' => 6],
            ['inv_no' => 3, 'inv_prd_no' => 'P2', 'inv_exp' => '1', 'inv_qte' => 1] + $row,
        ]);
    }

    public function test_index_migration_skips_duplicates_without_touching_rows(): void
    {
        $this->seedDuplicates();
        $this->assertSame(InventoryIdentityIndex::SKIPPED_DUPLICATES, InventoryIdentityIndex::ensure());
        $this->assertFalse(SchemaInspector::indexExists('invontaie', InventoryIdentityIndex::NAME));
        $this->assertSame(3, DB::table('invontaie')->count());
    }

    public function test_report_changes_nothing_and_archive_needs_confirmation(): void
    {
        $this->seedDuplicates();
        $this->artisan('inventory:duplicates')->expectsOutputToContain('1 duplicate identities')->assertSuccessful();
        $this->artisan('inventory:duplicates --archive')->assertFailed();
        $this->assertSame(3, DB::table('invontaie')->count());
        $this->artisan('inventory:identity-index')->assertFailed();
    }

    public function test_confirmed_archive_moves_older_copies_then_index_is_created(): void
    {
        $this->seedDuplicates();
        $this->artisan('inventory:duplicates --archive --confirm')->assertSuccessful();
        $this->assertSame([2, 3], DB::table('invontaie')->orderBy('inv_no')->pluck('inv_no')->map(fn ($n) => (int) $n)->all());
        $archived = DB::table('invontaie_duplicates_archive')->get();
        $this->assertCount(1, $archived);
        $this->assertSame('5', (string) $archived[0]->inv_exp, 'older copy kept in the archive, recoverable');
        $this->assertStringContainsString('kept inv_no 2', $archived[0]->archived_reason);

        $this->artisan('inventory:identity-index')->assertSuccessful();
        $this->assertTrue(SchemaInspector::indexExists('invontaie', InventoryIdentityIndex::NAME));
    }

    public function test_api_updates_the_newest_copy_while_duplicates_exist(): void
    {
        $this->seedDuplicates();
        $this->api('POST', '/api/invontaies', [
            'inv_lemp_no' => 1, 'inv_pntg_no' => 1, 'inv_usr_no' => 7, 'inv_prd_no' => 'P1',
            'inv_exp' => '9', 'inv_qte' => 9, 'inv_uuid' => 'A', 'inv_client_rev' => 1, 'base_rev' => 1,
        ])->assertStatus(200);
        $this->assertEquals(5.0, (float) DB::table('invontaie')->where('inv_no', 1)->value('inv_qte'));
        $this->assertEquals(9.0, (float) DB::table('invontaie')->where('inv_no', 2)->value('inv_qte'));
    }

    public function test_set_role_command(): void
    {
        $this->artisan('inventory:set-role employe admin')->assertSuccessful();
        $this->assertSame('admin', DB::table('users')->where('usr_no', 7)->value('usr_role'));
        $this->artisan('inventory:set-role employe superuser')->assertFailed();
        $this->tokenFor(7);
        $this->artisan('inventory:set-role employe employee')->assertSuccessful();
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', 7)->count(), 'demotion ends sessions');
    }
}
