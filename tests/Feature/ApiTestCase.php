<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Base class for API feature tests: migrated in-memory SQLite database,
 * reference rows, and helpers sending the X-API-KEY header plus, by default,
 * the personal token of employee 7.
 *
 *  - employee 7 ("employe")  and employee 8 ("autre"): role employee
 *  - user 9 ("chef"): role admin
 */
abstract class ApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected const KEY = 'test-api-key';
    protected const EMPLOYEE = 7;
    protected const OTHER_EMPLOYEE = 8;
    protected const ADMIN = 9;

    /** Whose token api() sends (null: no token). */
    protected ?int $as = self::EMPLOYEE;

    /** @var array<int, string> */
    private array $tokens = [];

    /**
     * True for test classes whose tests commit (no wrapping transaction, or
     * DDL, which MySQL commits implicitly). On a real database server the
     * next test then starts from a freshly migrated schema instead of
     * inheriting committed rows. SQLite :memory: is rebuilt anyway.
     */
    protected bool $testsCommit = false;

    protected function tearDown(): void
    {
        if ($this->testsCommit && config('database.default') !== 'sqlite') {
            RefreshDatabaseState::$migrated = false;
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.api_key' => self::KEY, 'inventory.legacy_clients' => false]);

        DB::table('lemplacement')->insert([['lemp_no' => 1, 'lemp_nom' => 'Dépôt A'], ['lemp_no' => 2, 'lemp_nom' => 'Dépôt B']]);
        DB::table('pointage')->insert([['pntg_no' => 1, 'pntg_nom' => 'Tour 1'], ['pntg_no' => 2, 'pntg_nom' => 'Tour 2']]);
        foreach ([[7, 'employe', 'employee', 1, 1], [8, 'autre', 'employee', 2, 2], [9, 'chef', 'admin', 1, 1]] as [$no, $nom, $role, $pntg, $lemp]) {
            DB::table('users')->insert([
                'usr_no' => $no, 'usr_nom' => $nom, 'usr_pas' => bcrypt('secret'), 'usr_role' => $role,
                'usr_pntg' => $pntg, 'usr_lemp' => $lemp, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('products')->insert([
            ['prd_no' => 'P1', 'prd_nom' => 'Produit 1', 'prd_qr' => null],
            ['prd_no' => 'P2', 'prd_nom' => 'Produit 2', 'prd_qr' => null],
        ]);
    }

    protected function tokenFor(int $usrNo): string
    {
        return $this->tokens[$usrNo] ??= User::findOrFail($usrNo)->createToken('test-device')->plainTextToken;
    }

    protected function api(string $method, string $uri, array $data = [], ?string $key = self::KEY, ?int $as = -1)
    {
        $as = $as === -1 ? $this->as : $as;
        $headers = ['Accept' => 'application/json'];
        if ($key !== null) {
            $headers['X-API-KEY'] = $key;
        }
        if ($as !== null) {
            $headers['Authorization'] = 'Bearer ' . $this->tokenFor($as);
        }
        // Each call is a separate HTTP request: no user carried over.
        $this->app['auth']->forgetGuards();
        return $this->json($method, $uri, $data, $headers);
    }

    protected function asEmployee(int $usrNo, string $method, string $uri, array $data = [])
    {
        return $this->api($method, $uri, $data, self::KEY, $usrNo);
    }

    protected function asAdmin(string $method, string $uri, array $data = [])
    {
        return $this->api($method, $uri, $data, self::KEY, self::ADMIN);
    }

    /** An old APK / old Windows build: shared key only, no token. */
    protected function legacyApi(string $method, string $uri, array $data = [])
    {
        return $this->api($method, $uri, $data, self::KEY, null);
    }

    protected function allowLegacyClients(bool $allow = true): void
    {
        config(['inventory.legacy_clients' => $allow]);
    }
}
