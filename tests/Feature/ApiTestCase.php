<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Base class for API feature tests: migrated in-memory SQLite database,
 * a few reference rows and helpers sending the X-API-KEY header.
 */
abstract class ApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected const KEY = 'test-api-key';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.api_key' => self::KEY]);

        DB::table('lemplacement')->insert([['lemp_no' => 1, 'lemp_nom' => 'Dépôt A'], ['lemp_no' => 2, 'lemp_nom' => 'Dépôt B']]);
        DB::table('pointage')->insert([['pntg_no' => 1, 'pntg_nom' => 'Tour 1'], ['pntg_no' => 2, 'pntg_nom' => 'Tour 2']]);
        DB::table('users')->insert([
            'usr_no' => 7, 'usr_nom' => 'employe', 'usr_pas' => bcrypt('secret'),
            'usr_pntg' => 1, 'usr_lemp' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products')->insert([
            ['prd_no' => 'P1', 'prd_nom' => 'Produit 1', 'prd_qr' => null],
            ['prd_no' => 'P2', 'prd_nom' => 'Produit 2', 'prd_qr' => null],
        ]);
    }

    protected function api(string $method, string $uri, array $data = [], ?string $key = self::KEY)
    {
        $headers = ['Accept' => 'application/json'];
        if ($key !== null) {
            $headers['X-API-KEY'] = $key;
        }
        return $this->json($method, $uri, $data, $headers);
    }
}
