<?php

namespace Tests\Feature;

use App\Models\Invontaie;
use App\Services\InventoryWriter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * MySQL deadlocks (1213) inside the inventory write are retried; when the
 * database stays busy the client gets 503 + Retry-After and nothing is
 * half-written.
 */
class DeadlockRetryTest extends ApiTestCase
{
    /** These tests commit (DDL / no wrapping transaction): see ApiTestCase. */
    protected bool $testsCommit = true;

    /** No wrapping test transaction: Laravel only retries outermost transactions. */
    public function beginDatabaseTransaction()
    {
    }

    private function writerFailing(int $deadlocks): object
    {
        $writer = new class extends InventoryWriter {
            public int $remaining = 0;
            public int $attempts = 0;

            protected function lockLine(array $identity): ?Invontaie
            {
                $this->attempts++;
                if ($this->remaining-- > 0) {
                    throw new QueryException('mysql', 'select * from invontaie for update', [],
                        new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
                }
                return parent::lockLine($identity);
            }
        };
        $writer->remaining = $deadlocks;
        $this->app->instance(InventoryWriter::class, $writer);
        return $writer;
    }

    private function line(array $o = []): array
    {
        return array_merge(['inv_lemp_no' => 1, 'inv_pntg_no' => 1, 'inv_usr_no' => 7, 'inv_prd_no' => 'P1',
            'inv_exp' => '10', 'inv_qte' => 10, 'inv_uuid' => 'A', 'inv_client_rev' => 1], $o);
    }

    public function test_deadlocks_are_retried_and_the_write_applied_once(): void
    {
        config(['inventory.write_attempts' => 3]);
        $writer = $this->writerFailing(2);
        $this->api('POST', '/api/invontaies', $this->line())->assertStatus(201)->assertJsonPath('data.inv_rev', 1);
        $this->assertSame(3, $writer->attempts);
        $this->assertSame(1, DB::table('invontaie')->count());
    }

    public function test_persistent_deadlock_returns_503_with_retry_after_and_writes_nothing(): void
    {
        config(['inventory.write_attempts' => 3, 'inventory.busy_retry_after' => 4]);
        $writer = $this->writerFailing(99);
        $this->api('POST', '/api/invontaies', $this->line())
            ->assertStatus(503)
            ->assertHeader('Retry-After', '4')
            ->assertJsonPath('code', 'busy');
        $this->assertSame(3, $writer->attempts);
        $this->assertSame(0, DB::table('invontaie')->count());
    }

    public function test_retried_update_still_applies_the_revision_rules(): void
    {
        $this->api('POST', '/api/invontaies', $this->line())->assertStatus(201);
        $this->writerFailing(1);
        // Another device with a stale base: still a conflict after the retry.
        $this->api('POST', '/api/invontaies', $this->line(['inv_uuid' => 'B', 'inv_client_rev' => 1, 'base_rev' => 0, 'inv_exp' => '3', 'inv_qte' => 3]))
            ->assertStatus(409);
        $this->writerFailing(1);
        $this->api('POST', '/api/invontaies', $this->line(['inv_client_rev' => 2, 'base_rev' => 1, 'inv_exp' => '12', 'inv_qte' => 12]))
            ->assertStatus(200)->assertJsonPath('data.inv_rev', 2);
    }
}
