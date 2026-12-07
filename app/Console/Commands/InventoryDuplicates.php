<?php

namespace App\Console\Commands;

use App\Support\InventoryIdentityIndex;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lists inventory lines sharing the same identity (emplacement, round, user,
 * product). Nothing is changed unless --archive AND --confirm are given; then
 * every copy except the newest (highest inv_no, the one the API updates) is
 * MOVED to invontaie_duplicates_archive, never discarded.
 */
class InventoryDuplicates extends Command
{
    protected $signature = 'inventory:duplicates
        {--archive : Move every copy except the newest of each identity to invontaie_duplicates_archive}
        {--confirm : Required with --archive}';

    protected $description = 'Report (and optionally archive) duplicate inventory identities';

    public const ARCHIVE = 'invontaie_duplicates_archive';

    public function handle(): int
    {
        $groups = InventoryIdentityIndex::duplicateGroups();
        if ($groups->isEmpty()) {
            $this->info('No duplicate identities. Create the index with: php artisan inventory:identity-index');
            return self::SUCCESS;
        }

        $rows = [];
        foreach ($groups as $g) {
            $copies = DB::table('invontaie')
                ->where((array) collect($g)->only(InventoryIdentityIndex::COLUMNS)->all())
                ->orderByDesc('inv_no')->get();
            foreach ($copies as $i => $c) {
                $rows[] = [$c->inv_no, $c->inv_lemp_no, $c->inv_pntg_no, $c->inv_usr_no, $c->inv_prd_no,
                    $c->inv_exp, $c->inv_qte, $c->inv_date, $i === 0 ? 'KEEP (newest)' : 'would archive'];
            }
        }
        $this->table(['inv_no', 'lemp', 'pntg', 'usr', 'prd', 'exp', 'qte', 'date', 'plan'], $rows);
        $this->warn($groups->count() . ' duplicate identities.');

        if (!$this->option('archive')) {
            $this->line('Nothing was changed. Review the values above (the API and the mobile app use the newest copy).');
            $this->line('To move the older copies to ' . self::ARCHIVE . ': php artisan inventory:duplicates --archive --confirm');
            return self::SUCCESS;
        }
        if (!$this->option('confirm')) {
            $this->error('--archive needs --confirm. Nothing was changed.');
            return self::FAILURE;
        }

        $this->ensureArchiveTable();
        $moved = DB::transaction(function () use ($groups) {
            $moved = 0;
            foreach ($groups as $g) {
                $identity = (array) collect($g)->only(InventoryIdentityIndex::COLUMNS)->all();
                $copies = DB::table('invontaie')->where($identity)->orderByDesc('inv_no')->lockForUpdate()->get();
                foreach ($copies->slice(1) as $c) {
                    DB::table(self::ARCHIVE)->insert(array_merge((array) $c, [
                        'archived_at' => now(),
                        'archived_reason' => 'duplicate identity, kept inv_no ' . $copies->first()->inv_no,
                    ]));
                    DB::table('invontaie')->where('inv_no', $c->inv_no)->delete();
                    $moved++;
                }
            }
            return $moved;
        });
        $this->info("{$moved} row(s) moved to " . self::ARCHIVE . '. Now run: php artisan inventory:identity-index');
        return self::SUCCESS;
    }

    private function ensureArchiveTable(): void
    {
        $columns = Schema::getColumnListing('invontaie');
        if (!Schema::hasTable(self::ARCHIVE)) {
            Schema::create(self::ARCHIVE, function (Blueprint $t) {
                $t->unsignedBigInteger('inv_no')->primary();
                $t->dateTime('archived_at');
                $t->string('archived_reason');
            });
        }
        // Every invontaie column is kept (nullable text), whatever the production schema has.
        foreach ($columns as $column) {
            if (!Schema::hasColumn(self::ARCHIVE, $column)) {
                Schema::table(self::ARCHIVE, function (Blueprint $t) use ($column) {
                    $t->text($column)->nullable();
                });
            }
        }
    }
}
