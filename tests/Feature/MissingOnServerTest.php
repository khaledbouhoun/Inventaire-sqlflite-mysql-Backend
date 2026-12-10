<?php

namespace Tests\Feature;

use App\Services\GestQrTombstones;
use Illuminate\Support\Facades\DB;

/**
 * A phone must tell an administrator's deletion (remove its copy) from a row
 * that vanished without trace (deleted directly in the database: send it
 * again). Both lists the phones refresh from can include deletions.
 */
class MissingOnServerTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        GestQrTombstones::reset();
    }

    private function line(array $o = []): array
    {
        return array_merge([
            'inv_lemp_no' => 1, 'inv_pntg_no' => 1, 'inv_prd_no' => 'P1',
            'inv_exp' => '5', 'inv_qte' => 5, 'inv_uuid' => 'phone-a', 'inv_client_rev' => 1,
        ], $o);
    }

    public function test_inventory_list_with_deleted_flags_tombstones_and_omits_vanished_rows(): void
    {
        $deleted = $this->api('POST', '/api/invontaies', $this->line())->assertCreated()->json('data.inv_no');
        $this->api('POST', '/api/invontaies', $this->line(['inv_prd_no' => 'P2', 'inv_uuid' => 'phone-b']))->assertCreated();
        $this->asAdmin('DELETE', "/api/invontaies/{$deleted}")->assertOk();

        // Default list unchanged: live lines only.
        $this->api('GET', '/api/invontaies?lemp_no=1&pntg_no=1')->assertOk()->assertJsonCount(1);

        $res = $this->api('GET', '/api/invontaies?lemp_no=1&pntg_no=1&with_deleted=1')->assertOk()->assertJsonCount(2);
        $res->assertHeader('X-Sync-Tombstones', '1');
        $rows = collect($res->json())->keyBy('inv_prd_no');
        $this->assertTrue($rows['P1']['inv_deleted']);
        $this->assertNotNull($rows['P1']['inv_deleted_at']);
        $this->assertFalse($rows['P2']['inv_deleted']);

        // Row removed directly in the database: in neither list.
        DB::table('invontaie')->where('inv_prd_no', 'P2')->delete();
        $this->api('GET', '/api/invontaies?lemp_no=1&pntg_no=1&with_deleted=1')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.inv_prd_no', 'P1');
    }

    public function test_vanished_inventory_line_is_recreated_with_base_rev_zero(): void
    {
        $no = $this->api('POST', '/api/invontaies', $this->line())->assertCreated()->json('data.inv_no');
        DB::table('invontaie')->where('inv_no', $no)->delete();

        // The phone's synchronized copy (rev 1, server no) is refused once...
        $this->api('POST', '/api/invontaies', $this->line(['inv_client_rev' => 2, 'base_rev' => 1, 'base_no' => $no]))
            ->assertStatus(409);
        // ...and recreated with the explicit "send again" decision.
        $this->api('POST', '/api/invontaies', $this->line(['inv_client_rev' => 2, 'base_rev' => 0]))
            ->assertCreated()->assertJsonPath('data.inv_exp', '5');
    }

    public function test_qr_deleted_through_the_api_leaves_a_tombstone_until_recreated(): void
    {
        $this->api('POST', '/api/gestqr', ['gqr_lemp_no' => 1, 'gqr_prd_no' => 'P1'])->assertCreated();
        $this->api('POST', '/api/gestqr', ['gqr_lemp_no' => 1, 'gqr_prd_no' => 'P2'])->assertCreated();
        $no = DB::table('gestqr')->where('gqr_prd_no', 'P1')->value('gqr_no');

        $this->asAdmin('DELETE', '/api/gestqr/1/' . self::EMPLOYEE . "/{$no}")->assertOk();
        $this->assertSame(1, DB::table('gestqr_deletions')->count());

        // Old phones: unchanged answer.
        $this->api('GET', '/api/gestqr/1/' . self::EMPLOYEE)->assertOk()->assertJsonCount(1);

        $res = $this->api('GET', '/api/gestqr/1/' . self::EMPLOYEE . '?with_deleted=1')->assertOk()->assertJsonCount(2);
        $res->assertHeader('X-Sync-Tombstones', '1');
        $rows = collect($res->json())->keyBy('gqr_prd_no');
        $this->assertTrue($rows['P1']['gqr_deleted']);
        $this->assertArrayNotHasKey('gqr_deleted', $rows['P2']);

        // A row deleted directly in the database leaves no tombstone.
        DB::table('gestqr')->where('gqr_prd_no', 'P2')->delete();
        $this->api('GET', '/api/gestqr/1/' . self::EMPLOYEE . '?with_deleted=1')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.gqr_prd_no', 'P1')->assertJsonPath('0.gqr_deleted', true);

        // Generating the QR again clears the tombstone.
        $this->api('POST', '/api/gestqr/generate', ['gqr_lemp_no' => 1, 'gqr_prd_no' => 'P1', 'prd_qr' => 'P1 / Produit 1'])
            ->assertCreated();
        $this->assertSame(0, DB::table('gestqr_deletions')->count());
    }

    public function test_empty_qr_list_with_deleted_is_an_empty_list_not_a_404(): void
    {
        $this->api('GET', '/api/gestqr/1/' . self::EMPLOYEE)->assertNotFound();
        $this->api('GET', '/api/gestqr/1/' . self::EMPLOYEE . '?with_deleted=1')->assertOk()->assertJsonCount(0);
    }

    public function test_product_list_answers_304_when_unchanged(): void
    {
        $first = $this->api('GET', '/api/products')->assertOk()->assertJsonCount(2);
        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['If-None-Match' => $etag]);
        $this->api('GET', '/api/products')->assertStatus(304);

        DB::table('products')->where('prd_no', 'P1')->update(['prd_nom' => 'Renommé']);
        $this->app['auth']->forgetGuards();
        $changed = $this->api('GET', '/api/products')->assertOk()->assertJsonPath('0.prd_nom', 'Renommé');
        $this->assertNotSame($etag, $changed->headers->get('ETag'));
    }
}
