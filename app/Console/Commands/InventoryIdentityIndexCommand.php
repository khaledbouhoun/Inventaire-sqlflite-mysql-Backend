<?php

namespace App\Console\Commands;

use App\Support\InventoryIdentityIndex;
use Illuminate\Console\Command;

class InventoryIdentityIndexCommand extends Command
{
    protected $signature = 'inventory:identity-index';
    protected $description = 'Create the unique (emplacement, round, user, product) index on invontaie when no duplicates remain';

    public function handle(): int
    {
        $result = InventoryIdentityIndex::ensure();
        match ($result) {
            InventoryIdentityIndex::CREATED => $this->info('Unique index ' . InventoryIdentityIndex::NAME . ' created.'),
            InventoryIdentityIndex::ALREADY_PRESENT => $this->info('Unique index already present.'),
            InventoryIdentityIndex::NO_TABLE => $this->warn('Table invontaie does not exist.'),
            default => $this->error('Duplicate identities exist, index not created. See: php artisan inventory:duplicates'),
        };
        return $result === InventoryIdentityIndex::SKIPPED_DUPLICATES ? self::FAILURE : self::SUCCESS;
    }
}
